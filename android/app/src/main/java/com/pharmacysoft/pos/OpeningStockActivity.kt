package com.pharmacysoft.pos

import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.text.InputType
import android.view.View
import android.widget.LinearLayout
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import org.json.JSONObject

/**
 * Opening stock: what a branch already had when it started on the system, counted shelf by
 * shelf. Each count is a draft (scan a pack, type how many) that is posted once checked.
 * Big lists from a spreadsheet are imported on the web; both end up here.
 */
class OpeningStockActivity : ListScreenActivity() {
    private var locked = false

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setUpList("Opening stock", null)
        findViewById<View>(R.id.filtersScroll).visibility = View.GONE
        addTopAction(R.drawable.ic_add, "New count") { newCount() }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
    }

    override fun onResume() {
        super.onResume()
        if (ready) reload()
    }

    override fun reload() {
        if (content.childCount == 0) state.loading("Loading…") else busy(true)
        lifecycleScope.launch {
            try {
                val res = api.get("/stock-imports") as JSONObject
                locked = res.optBoolean("locked")
                val imports = res.optJSONArray("imports").objects()
                content.removeAllViews()
                if (locked) content.addView(listCard("Opening stock is locked", listOf("This branch's opening stock is done. Use Receive goods or a stock adjustment instead."),
                    status = Status("Locked", R.color.muted, R.color.bg), onClick = null))
                if (imports.isEmpty() && !locked) state.empty(R.drawable.ic_barcode, "No counts yet",
                    "Start a count, then scan each pack on the shelf and type how many there are.", "Start a count", ::newCount)
                else state.hide()
                imports.forEach { i ->
                    val errors = i.optInt("errors")
                    val warnings = i.optInt("warnings")
                    content.addView(listCard(i.optString("name"), listOf(
                        "${i.optInt("rows")} ${if (i.optInt("rows") == 1) "line" else "lines"}" +
                            (if (errors > 0) " · $errors with errors" else "") + (if (warnings > 0) " · $warnings to check" else ""),
                        listOfNotNull(i.optStringOrNull("created_by"), i.optStringOrNull("posted_at")?.let { "posted ${Dates.stamp(it)}" } ?: "started ${Dates.stamp(i.optStringOrNull("created_at"))}").joinToString(" · "),
                    ), i.optLongOrNull("value")?.let { rs(it) }, statusOf(i.optString("status"))) { OpeningDraftActivity.open(this@OpeningStockActivity, i.getInt("id")) })
                }
            } catch (e: Exception) {
                if (!handleAuth(e)) state.error(e) { reload() }
            } finally {
                busy(false)
            }
        }
    }

    private fun newCount() {
        if (locked) return showError("Opening stock is locked", "This branch's opening stock is done. An admin can unlock it on the web.")
        val sheet = Sheet(this).title("Start a count", "Name it after the shelf or area, so two people can count different shelves.")
        val name = sheet.textInput("Name", "Count ${Time.day(java.util.Date())}", "e.g. Rack A, fridge",
            InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 150)
        val error = sheet.errorLine()
        sheet.button("Start", keepOpen = true) {
            val n = name.text.toString().trim()
            if (n.length < 2) return@button error.showError("Give it a name.")
            hideKeyboard()
            working("Starting…", "Couldn't start") {
                val draft = api.post("/stock-imports", JSONObject().put("name", n).put("rows", org.json.JSONArray())) as JSONObject
                sheet.dismiss()
                OpeningDraftActivity.open(this, draft.getInt("id"))
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }
}

/** One opening-stock count: scan, type the quantity, fix what is flagged, post. */
class OpeningDraftActivity : ScanDocActivity() {
    private var importId = 0
    private var summary: JSONObject? = null
    private val rows = mutableListOf<JSONObject>()
    private var lastPage = 1
    private var page = 1
    private var filter = "all"

    override val continuousCamera = false
    private val isDraft get() = summary?.optString("status") == "draft"

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        importId = intent.getIntExtra(EXTRA_ID, 0)
        setUpDoc("Opening stock")
        state.loading("Loading…")
        load()
    }

    /** Reloads from page 1 (rows are re-checked on the server after every change). */
    private fun load(more: Boolean = false) {
        lifecycleScope.launch {
            try {
                val next = if (more) page + 1 else 1
                val res = api.get("/stock-imports/$importId", mapOf("page" to next, "filter" to filter)) as JSONObject
                val list = res.getJSONObject("rows")
                if (!more) rows.clear()
                rows += list.optJSONArray("data").objects()
                page = next
                lastPage = list.optInt("last_page", 1)
                render(res)
            } catch (e: Exception) {
                if (!handleAuth(e)) state.error(e) { state.loading("Loading…"); load() }
            }
        }
    }

    private fun render(s: JSONObject) {
        summary = s
        state.hide()
        val status = s.optString("status")
        topBar(s.optString("name"), back = true)
        topSummary(statusOf(status).label)
        val actions = findViewById<LinearLayout>(R.id.actions)
        actions.removeAllViews()
        if (isDraft) addTopAction(R.drawable.ic_delete, "Discard") { discard() }
        if (status == "posted") addTopAction(R.drawable.ic_return, "Reverse") { reverse() }

        val errors = s.optInt("errors")
        val warnings = s.optInt("warnings")
        header("${s.optInt("row_count")} ${if (s.optInt("row_count") == 1) "line" else "lines"} counted",
            listOf(if (errors > 0) "$errors with errors" else "", if (warnings > 0) "$warnings to check" else "",
                s.optStringOrNull("posted_at")?.let { "Posted ${Dates.stamp(it)}" }.orEmpty()).filter { it.isNotEmpty() }.joinToString(" · ").ifEmpty { null },
            null)
        showScanBox(isDraft)

        content.removeAllViews()
        if (errors > 0 || warnings > 0 || filter != "all") {
            val chips = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; setPadding(0, 0, 0, dp(8)) }
            listOf("all" to "All", "errors" to "Errors ($errors)", "warnings" to "To check ($warnings)").forEach { (key, label) ->
                chips.addView(chip(label, key == filter) { if (key != filter) { filter = key; load() } })
            }
            content.addView(android.widget.HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(chips) })
        }
        if (rows.isEmpty()) {
            content.addView(text(if (isDraft && filter == "all") "Scan a pack on the shelf, or type its name above. You'll be asked how many there are." else "Nothing here.",
                16f, R.color.muted).apply { gravity = android.view.Gravity.CENTER; setPadding(dp(16), dp(48), dp(16), dp(48)) })
        }
        rows.forEach { content.addView(rowCard(it)) }
        if (page < lastPage) content.addView(button("Show more", ButtonKind.SECONDARY) { load(more = true) }, lp(height = dp(50)))

        val value = s.optLongOrNull("value")
        footer(if (value != null) "Value at cost" else "${s.optInt("row_count")} lines", value?.let { rs(it) } ?: "",
            if (isDraft) "Post" else null) { post() }
        footerButton.alpha = if (errors == 0 && s.optInt("row_count") > 0) 1f else 0.55f
    }

    private fun rowCard(r: JSONObject): View {
        val product = r.optJSONObject("product")
        val unit = r.optJSONObject("unit")?.optString("name").orEmpty()
        val raw = r.optJSONObject("raw")
        val title = product?.optString("name") ?: listOfNotNull(raw?.optStringOrNull("name"), raw?.optStringOrNull("code")).joinToString(" ").ifEmpty { "Row ${r.optInt("row_no")}" }
        val cost = r.optLongOrNull("unit_cost")
        val details = listOf(
            "${r.optInt("quantity")} $unit",
            listOfNotNull(r.optStringOrNull("batch_no")?.let { "Batch $it" } ?: "No batch no.", Dates.expiry(r.optStringOrNull("expiry_date"))?.let { "Exp $it" } ?: "No expiry",
                r.optStringOrNull("rack")?.let { "Rack $it" }).joinToString(" · "),
            listOfNotNull(cost?.let { "Cost ${rs(it)}" }, r.optLongOrNull("mrp")?.let { "MRP ${rs(it)}" }).joinToString(" · ").let { if (it.isNotEmpty() && unit.isNotEmpty()) "$it per $unit" else it },
        )
        val problems = r.optJSONArray("errors").strings().map { it to true } + r.optJSONArray("warnings").strings().map { it to false }
        return listCard(title, details, cost?.let { rs(it * r.optInt("quantity")) }, problems = problems,
            onClick = if (isDraft) ({ editRow(r, product) }) else null)
    }

    // ── Adding ──

    override fun onCode(code: String, fromCamera: Boolean) {
        if (!isDraft) return
        lifecycleScope.launch {
            try {
                val found = api.get("/stock/check", mapOf("code" to code)) as JSONObject
                val product = found.getJSONObject("product")
                val gs1 = found.optJSONObject("gs1")
                val batch = gs1?.optStringOrNull("batch_no")
                // Already counted (same pack and batch)? Open that line instead of adding a second one.
                rows.firstOrNull { it.optJSONObject("product")?.optInt("id") == product.optInt("id") && (batch == null || it.optStringOrNull("batch_no") == batch) }
                    ?.let { return@launch editRow(it, it.optJSONObject("product"), note = "Already counted — change the quantity if needed.") }
                newRow(product, found.optIntOrNull("product_unit_id"), batch, gs1?.optStringOrNull("expiry_date"))
            } catch (e: Exception) {
                if (handleAuth(e)) return@launch
                showMessage(if (e is ApiException && e.status == 404) unknownBarcode(e.body?.optStringOrNull("barcode") ?: code, fromCamera) { onCode(code, fromCamera = false) } else e.message)
            }
        }
    }

    override fun onProduct(product: JSONObject) {
        if (isDraft) newRow(product, null, null, null)
    }

    private fun newRow(product: JSONObject, unitId: Int?, batchNo: String?, expiry: String?) =
        rowSheet(product, unitId, JSONObject().put("quantity", 1).put("batch_no", batchNo ?: "").put("expiry_date", expiry ?: JSONObject.NULL), null)

    private fun editRow(r: JSONObject, product: JSONObject?, note: String? = null) {
        if (product == null) {
            // The file's name or code didn't match a product: pick the right one first.
            pickProduct("Which product is “${r.optJSONObject("raw")?.optString("name") ?: r.optJSONObject("raw")?.optString("code")}”?") { rowSheet(it, null, r, r.getInt("id")) }
            return
        }
        // Count lines carry the product without its packs: load them so the pack can be changed.
        if (product.optJSONArray("units") == null) {
            working("Loading…", "Couldn't open") {
                val full = api.get("/products/${product.getInt("id")}") as JSONObject
                rowSheet(full, r.optJSONObject("unit")?.optInt("id"), r, r.getInt("id"), note)
            }
            return
        }
        rowSheet(product, r.optJSONObject("unit")?.optInt("id"), r, r.getInt("id"), note)
    }

    /** Add ([rowId] null) or change a counted line. Prices are per the chosen pack. */
    private fun rowSheet(product: JSONObject, unitId: Int?, r: JSONObject, rowId: Int?, note: String? = null) {
        val packs = Packs.of(product)
        val name = product.optStringOrNull("display_name") ?: product.optString("name")
        val sheet = Sheet(this).title(name, note ?: "How many are on the shelf?")
        val pack = sheet.packChips("Counted in", packs, unitId?.let { packs.byId(it) } ?: packs.purchase)
        val qty = Stepper(r.optInt("quantity", 1), min = 1)
        sheet.section("Quantity"); sheet.body.addView(qty.view)
        val batch = field("Batch no.", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS, 50).apply { setText(r.optStringOrNull("batch_no").orEmpty()) }
        val expiry = expiryField(r.optStringOrNull("expiry_date"))
        sheet.pair("Batch no." to batch, "Expiry" to expiry)
        val cost = moneyField(r.optLongOrNull("unit_cost"))
        val mrp = moneyField(r.optLongOrNull("mrp"))
        sheet.pair("Cost per pack (Rs.)" to cost, "MRP per pack (Rs.)" to mrp)
        val rack = sheet.textInput("Rack (optional)", r.optStringOrNull("rack"), "e.g. A3", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS, 30)
        val error = sheet.errorLine()
        sheet.button(if (rowId == null) "Add" else "Save", keepOpen = true) {
            val exp = expiry.text.toString().trim()
            val expYmd = if (exp.isEmpty()) "" else Dates.parseExpiry(exp)
            val c = cost.paisa()
            val m = mrp.paisa()
            when {
                qty.read() < 1 -> return@button error.showError("Enter how many.")
                expYmd == null -> return@button error.showError("Expiry like 06/2027 or 30/06/2027.")
                c.isFailure || m.isFailure -> return@button error.showError("Cost and MRP must be amounts, e.g. 120 or 85.50.")
            }
            val body = JSONObject()
                .put("product_id", product.getInt("id"))
                .apply { pack()?.let { put("product_unit_id", it.id) } }
                .put("quantity", qty.read())
                .put("batch_no", batch.text.toString().trim())
                .put(if (rowId == null) "expiry" else "expiry_date", expYmd.ifEmpty { JSONObject.NULL })
                .put("unit_cost", c.getOrNull() ?: JSONObject.NULL)
                .put("mrp", m.getOrNull() ?: JSONObject.NULL)
                .put("rack", rack.text.toString().trim().ifEmpty { JSONObject.NULL })
            hideKeyboard()
            working("Saving…") {
                val res = (if (rowId == null) api.post("/stock-imports/$importId/rows", body) else api.put("/stock-imports/$importId/rows/$rowId", body)) as JSONObject
                sheet.dismiss()
                val problems = res.optJSONArray("errors").strings()
                showMessage(if (problems.isNotEmpty()) "$name: ${problems.joinToString("; ")}" else "${if (rowId == null) "Added" else "Saved"} $name", error = problems.isNotEmpty())
                load()
            }
        }
        if (rowId != null) sheet.button("Remove line", ButtonKind.DANGER_QUIET) {
            working("Removing…") { api.delete("/stock-imports/$importId/rows/$rowId"); load() }
        }
        sheet.show()
    }

    // ── Post / discard / reverse ──

    private fun post() {
        val s = summary ?: return
        val errors = s.optInt("errors")
        if (s.optInt("row_count") == 0) return showError("Nothing counted yet", "Scan the first pack.")
        if (errors > 0) {
            Sheet(this, centered = true).title("Not ready to post").message("$errors ${if (errors == 1) "line has" else "lines have"} errors. Fix or remove them first.")
                .apply { buttonPair("Close", "Show them") { filter = "errors"; load() } }.show()
            return
        }
        confirm("Post ${s.optString("name")}?", "Adds ${s.optInt("row_count")} ${if (s.optInt("row_count") == 1) "line" else "lines"} to ${session.branch?.name ?: "this branch"}'s stock" +
            (s.optLongOrNull("value")?.let { ", worth ${rs(it)} at cost" } ?: "") + ".", "Post") {
            working("Posting…", "Not posted") {
                api.post("/stock-imports/$importId/post")
                toast("Posted — stock added")
                filter = "all"
                load()
            }
        }
    }

    private fun discard() = confirm("Discard this count?", "Its lines are removed. Nothing was added to stock yet.", "Discard", danger = true) {
        working("Discarding…", "Not discarded") { api.delete("/stock-imports/$importId"); finish() }
    }

    private fun reverse() = confirm("Reverse this opening stock?", "Takes its stock back out. Only possible while none of it has been sold, adjusted or added to.", "Reverse", danger = true) {
        working("Reversing…", "Not reversed") { api.post("/stock-imports/$importId/reverse"); load() }
    }

    companion object {
        const val EXTRA_ID = "import_id"

        fun open(context: Context, id: Int) = context.startActivity(Intent(context, OpeningDraftActivity::class.java).putExtra(EXTRA_ID, id))
    }
}
