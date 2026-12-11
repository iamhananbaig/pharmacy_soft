package com.pharmacysoft.pos

import android.os.Bundle
import android.text.Editable
import android.text.TextWatcher
import android.view.View
import android.widget.EditText
import android.widget.LinearLayout
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONObject

/**
 * Receive goods: deliveries being checked in (drafts) and those already posted. A new
 * receipt starts from a purchase order that was sent, or straight from a supplier.
 */
open class ListScreenActivity : InventoryActivity() {
    protected lateinit var content: LinearLayout
    protected lateinit var filters: LinearLayout
    protected lateinit var search: EditText
    protected lateinit var state: StateView
    private var searchJob: Job? = null

    protected val ready: Boolean get() = ::content.isInitialized

    protected fun setUpList(title: String, searchHint: String?) {
        setContentView(R.layout.activity_stock)
        topBar(title, back = !isTaskRoot)
        topSummary(session.branch?.name)
        content = findViewById(R.id.content)
        filters = findViewById(R.id.filters)
        search = findViewById(R.id.search)
        state = StateView(window.decorView)
        findViewById<View>(R.id.camera).visibility = View.GONE
        if (searchHint == null) findViewById<View>(R.id.searchRow).visibility = View.GONE
        else {
            search.hint = searchHint
            search.addTextChangedListener(object : TextWatcher {
                override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
                override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
                override fun afterTextChanged(s: Editable?) {
                    searchJob?.cancel()
                    searchJob = lifecycleScope.launch { delay(350); reload() }
                }
            })
        }
    }

    protected fun renderChips(options: List<Pair<String, String>>, selected: String, onPick: (String) -> Unit) {
        filters.removeAllViews()
        options.forEach { (key, label) -> filters.addView(chip(label, key == selected) { if (key != selected) onPick(key) }) }
    }

    protected val query: String get() = search.text.toString().trim()

    /** Subclasses load their list here. */
    protected open fun reload() {}

    /**
     * Loads a paginated list into [content]: rows from [fetch] (page → JSON with `data`,
     * `next_page_url`) drawn by [row]; "Show more" for the next page.
     */
    protected fun pagedList(fetch: suspend (Int) -> JSONObject, row: (JSONObject) -> View, emptyTitle: String, emptyText: String?,
                            emptyAction: Pair<String, () -> Unit>? = null, before: (LinearLayout) -> Unit = {}) {
        if (content.childCount == 0) state.loading("Loading…") else busy(true)
        lifecycleScope.launch {
            try {
                val res = fetch(1)
                content.removeAllViews()
                before(content)
                val rows = res.optJSONArray("data").objects()
                if (rows.isEmpty()) state.empty(R.drawable.ic_package, emptyTitle, emptyText, emptyAction?.first, emptyAction?.second) else state.hide()
                rows.forEach { content.addView(row(it)) }
                addMore(res, 1, fetch, row)
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                if (!handleAuth(e)) state.error(e) { content.removeAllViews(); reload() }
            } finally {
                busy(false)
            }
        }
    }

    private fun addMore(res: JSONObject, page: Int, fetch: suspend (Int) -> JSONObject, row: (JSONObject) -> View) {
        if (res.optStringOrNull("next_page_url") == null) return
        val more = button("Show more", ButtonKind.SECONDARY) {}
        more.setOnClickListener {
            more.isEnabled = false
            more.text = "Loading…"
            lifecycleScope.launch {
                try {
                    val next = fetch(page + 1)
                    content.removeView(more)
                    next.optJSONArray("data").objects().forEach { content.addView(row(it)) }
                    addMore(next, page + 1, fetch, row)
                } catch (e: Exception) {
                    more.isEnabled = true
                    more.text = "Show more"
                    fail("Couldn't load more", e)
                }
            }
        }
        content.addView(more, lp(height = dp(50)).apply { topMargin = dp(4) })
    }
}

class ReceivingActivity : ListScreenActivity() {
    private var filter = "draft"

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setUpList("Receive goods", "GRN or invoice number")
        if (session.can("purchases:receive")) addTopAction(R.drawable.ic_add, "New receipt") { newReceipt() }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
        renderFilters()
    }

    override fun onResume() {
        super.onResume()
        if (ready) reload() // back from a receipt: its status or total may have changed
    }

    private fun renderFilters(): Unit = renderChips(listOf("draft" to "In progress", "posted" to "Posted", "invoice_pending" to "Invoice pending", "all" to "All"), filter) {
        filter = it; renderFilters(); content.removeAllViews(); reload()
    }

    override fun reload() {
        val canReceive = session.can("purchases:receive")
        pagedList(
            { page -> api.get("/grns", mapOf("status" to filter.takeIf { it != "all" }, "search" to query, "page" to page, "per_page" to 30)) as JSONObject },
            { g ->
                val status = g.optString("status")
                listCard(g.optJSONObject("supplier")?.optString("name").orEmpty(), listOf(
                    listOfNotNull(g.optString("number"), g.optStringOrNull("supplier_invoice_no")?.let { "Invoice $it" }
                        ?: if (g.optBoolean("invoice_pending")) "Invoice pending" else null,
                        g.optJSONObject("purchase_order")?.optString("number")).joinToString(" · "),
                    "${g.optInt("items")} ${if (g.optInt("items") == 1) "item" else "items"} · " +
                        if (status == "draft") "started ${Dates.stamp(g.optStringOrNull("created_at"))}" else "posted ${Dates.stamp(g.optStringOrNull("posted_at"))}",
                ), rs(g.optLong("total")), statusOf(status)) { GrnActivity.open(this, g.getInt("id")) }
            },
            when (filter) { "draft" -> "No deliveries in progress"; "invoice_pending" -> "No invoices pending"; else -> "No receipts" },
            if (filter == "draft") "When goods arrive, start a receipt and scan the packs." else null,
            if (filter == "draft" && canReceive) "Receive goods" to ::newReceipt else null,
        )
    }

    /** From a sent order (its lines come in), or straight from a supplier. */
    private fun newReceipt() {
        working("Loading orders…", "Couldn't start") {
            val orders = (api.get("/purchase-orders", mapOf("status" to "open", "per_page" to 50)) as JSONObject)
                .optJSONArray("data").objects().filter { it.optString("status") in listOf("sent", "partial") }
            val sheet = Sheet(this).title("Receive goods", "Is this delivery for an order you sent?")
            if (orders.isEmpty()) sheet.message("No orders are waiting for delivery.")
            orders.forEach { o ->
                sheet.body.addView(listCard(o.optJSONObject("supplier")?.optString("name").orEmpty(),
                    listOf("${o.optString("number")} · ${o.optInt("items")} ${if (o.optInt("items") == 1) "item" else "items"} · sent ${Dates.stamp(o.optStringOrNull("sent_at"))}"),
                    rs(o.optLong("total")), statusOf(o.optString("status"))) {
                    sheet.dismiss()
                    start(JSONObject().put("purchase_order_id", o.getInt("id")))
                })
            }
            sheet.button("No order — choose the supplier", ButtonKind.SECONDARY) {
                pickSupplier { s -> start(JSONObject().put("supplier_id", s.getInt("id"))) }
            }
            sheet.show()
        }
    }

    private fun start(body: JSONObject) = working("Starting…", "Couldn't start") {
        val grn = api.post("/grns", body) as JSONObject
        GrnActivity.open(this, grn.getInt("id"))
    }
}
