package com.pharmacysoft.pos

import android.content.Intent
import android.os.Bundle
import android.view.View
import android.widget.Button
import android.widget.TextView
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject

/**
 * Purchase orders on the phone: see what is on order, send an order to the supplier
 * (marked sent, shared on WhatsApp / SMS), receive it, or close it. New orders come from
 * the reorder list (what is at or under its minimum), one draft per supplier. Detailed
 * editing of an order stays on the web.
 */
class OrdersActivity : ListScreenActivity() {
    private var filter = "open"

    /** Reorder list: the server's suggestion, with the person's changes on top. */
    private class Pick(val row: JSONObject, var included: Boolean, var unitId: Int, var quantity: Int, var supplier: JSONObject?)
    private var picks: List<Pick> = emptyList()

    private val canOrder get() = session.can("purchases:order")

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setUpList("Purchase orders", "Order number")
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
        findViewById<Button>(R.id.listFooterButton).setOnClickListener { createOrders() }
        renderFilters()
    }

    override fun onResume() {
        super.onResume()
        if (ready && filter != "reorder") reload()
        else if (ready && picks.isEmpty()) reload()
    }

    private fun renderFilters(): Unit = renderChips(listOf("open" to "Open", "all" to "All", "reorder" to "Reorder"), filter) {
        filter = it
        renderFilters()
        content.removeAllViews()
        findViewById<View>(R.id.searchRow).visibility = if (it == "reorder") View.GONE else View.VISIBLE
        reload()
    }

    override fun reload() {
        findViewById<View>(R.id.listFooter).visibility = View.GONE
        if (filter == "reorder") return loadSuggestions()
        pagedList(
            { page -> api.get("/purchase-orders", mapOf("status" to filter.takeIf { it != "all" }, "search" to query, "page" to page, "per_page" to 30)) as JSONObject },
            { o ->
                listCard(o.optJSONObject("supplier")?.optString("name").orEmpty(), listOf(
                    "${o.optString("number")} · ${o.optInt("items")} ${if (o.optInt("items") == 1) "item" else "items"}" +
                        (Dates.day(o.optStringOrNull("expected_date"))?.let { " · due $it" } ?: ""),
                    o.optStringOrNull("sent_at")?.let { "Sent ${Dates.stamp(it)}" } ?: "Made ${Dates.stamp(o.optStringOrNull("created_at"))}",
                ), rs(o.optLong("total")), statusOf(o.optString("status"))) { showOrder(o.getInt("id")) }
            },
            if (filter == "open") "Nothing on order" else "No orders",
            if (filter == "open") "Orders you make from the reorder list show up here until they are received." else null,
            if (filter == "open" && canOrder) "See what to reorder" to { filter = "reorder"; renderFilters(); content.removeAllViews(); reload() } else null,
        )
    }

    // ── One order ──

    private fun showOrder(id: Int) = working("Loading…", "Couldn't open") {
        val o = api.get("/purchase-orders/$id") as JSONObject
        val status = o.optString("status")
        val supplier = o.optJSONObject("supplier")
        val sheet = Sheet(this).title(o.optString("number"), listOfNotNull(supplier?.optString("name"), statusOf(status).label).joinToString(" · "))
        o.optJSONArray("lines").objects().forEach { l ->
            val packs = Packs.of(l.optJSONObject("product"))
            val unit = l.optJSONObject("unit")?.optString("name").orEmpty()
            val qty = l.optInt("quantity")
            val bonus = l.optInt("bonus_qty")
            val rate = l.optLongOrNull("unit_cost")
            val received = l.optLong("received_base")
            sheet.body.addView(listCard(l.optJSONObject("product")?.optString("name").orEmpty(), listOfNotNull(
                "$qty $unit" + (if (bonus > 0) " + $bonus free" else "") + (rate?.let { " × ${rs(it)}" } ?: " · no rate"),
                if (received > 0) "Received ${packs.describe(received)} · still due ${packs.describe(l.optLong("outstanding_base"))}" else null,
            ), rate?.let { rs(it * qty) }, onClick = null))
        }
        sheet.body.addView(keyValue("Total", rs(o.optLong("total")), strong = true))
        o.optStringOrNull("notes")?.let { sheet.body.addView(text("Note: $it", 14f, R.color.muted).apply { setPadding(0, dp(6), 0, 0) }) }
        val grns = o.optJSONArray("grns").objects()
        if (grns.isNotEmpty()) sheet.body.addView(text("Receipts: " + grns.joinToString(", ") { "${it.optString("number")} (${statusOf(it.optString("status")).label.lowercase()})" }, 14f, R.color.muted).apply { setPadding(0, dp(6), 0, 0) })

        val draftGrn = grns.firstOrNull { it.optString("status") == "draft" }
        if (status in listOf("sent", "partial") && session.can("purchases:receive")) {
            sheet.button(if (draftGrn != null) "Continue receiving (${draftGrn.optString("number")})" else "Receive this delivery") {
                if (draftGrn != null) GrnActivity.open(this, draftGrn.getInt("id"))
                else working("Starting…", "Couldn't start") {
                    GrnActivity.open(this, (api.post("/grns", JSONObject().put("purchase_order_id", id)) as JSONObject).getInt("id"))
                }
            }
        }
        if (status == "draft" && canOrder) sheet.button("Send to supplier") { send(o, markSent = true) }
        if (status in listOf("sent", "partial")) sheet.button("Share again", ButtonKind.SECONDARY) { send(o, markSent = false) }
        if (status in listOf("draft", "sent", "partial") && canOrder) {
            val nothingReceived = o.optJSONArray("lines").objects().all { it.optLong("received_base") == 0L }
            sheet.button(if (nothingReceived) "Cancel order" else "Close order", ButtonKind.DANGER_QUIET) {
                confirm(if (nothingReceived) "Cancel ${o.optString("number")}?" else "Close ${o.optString("number")}?",
                    if (nothingReceived) "Nothing has been received on it. It stops counting as on order."
                    else "What was received stays. The rest no longer counts as on order.",
                    if (nothingReceived) "Cancel order" else "Close order", danger = true) {
                    working("Saving…") { api.post("/purchase-orders/$id/close"); toast("Order ${if (nothingReceived) "cancelled" else "closed"}"); reload() }
                }
            }
        }
        sheet.button("Done", ButtonKind.SECONDARY)
        sheet.show()
    }

    /** Marks a draft as sent (optional), then opens Android's share sheet with the order as text. */
    private fun send(o: JSONObject, markSent: Boolean) {
        val text = buildString {
            appendLine("Purchase order ${o.optString("number")}")
            appendLine(session.branch?.name.orEmpty())
            Dates.day(o.optStringOrNull("expected_date"))?.let { appendLine("Needed by $it") }
            appendLine()
            o.optJSONArray("lines").objects().forEachIndexed { i, l ->
                val bonus = l.optInt("bonus_qty")
                appendLine("${i + 1}. ${l.optJSONObject("product")?.optString("name")} — ${l.optInt("quantity")} ${l.optJSONObject("unit")?.optString("name")}" + if (bonus > 0) " + $bonus free" else "")
            }
            o.optStringOrNull("notes")?.let { appendLine(); appendLine(it) }
        }.trim()
        fun share() = startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text), "Send the order"))
        if (!markSent) return share()
        working("Sending…", "Not sent") {
            api.post("/purchase-orders/${o.getInt("id")}/send")
            reload()
            share()
        }
    }

    // ── Reorder ──

    private fun loadSuggestions() {
        state.loading("Working out what to reorder…")
        lifecycleScope.launch {
            try {
                val items = (api.get("/purchasing/suggestions") as JSONObject).optJSONArray("items").objects()
                picks = items.map { r ->
                    val supplier = r.optJSONObject("supplier")
                    Pick(r, supplier != null, r.optInt("product_unit_id"), r.optInt("quantity"), supplier)
                }
                renderSuggestions()
            } catch (e: Exception) {
                if (!handleAuth(e)) state.error(e) { loadSuggestions() }
            }
        }
    }

    private fun renderSuggestions() {
        if (filter != "reorder") return
        content.removeAllViews()
        if (picks.isEmpty()) {
            state.empty(R.drawable.ic_check, "Nothing to reorder", "Products at or under their minimum stock show up here. Set minimums in Price & stock.")
            return
        }
        state.hide()
        content.addView(text("Tap a product to change the quantity or supplier.", 14f, R.color.muted).apply { setPadding(dp(4), 0, 0, dp(8)) })
        picks.forEach { p ->
            val r = p.row
            val packs = Packs.of(r)
            val unit = packs.byId(p.unitId)
            val cost = r.optLongOrNull("unit_cost")?.takeIf { p.unitId == r.optInt("product_unit_id") }
            content.addView(listCard(r.optString("name"), listOf(
                "Have ${packs.describe(r.optLong("sellable"))} · minimum ${packs.describe(r.optLong("min_stock"))}" +
                    (r.optLong("on_order").takeIf { it > 0 }?.let { " · on order ${packs.describe(it)}" } ?: ""),
                "Order ${p.quantity} ${unit?.name.orEmpty()} from ${p.supplier?.optString("name") ?: "— choose a supplier"}",
            ), cost?.let { rs(it * p.quantity) },
                if (p.included) Status("Ordering", R.color.success, R.color.success_soft) else Status("Skipped", R.color.muted, R.color.bg),
                onClick = if (canOrder) ({ editPick(p) }) else null))
        }
        val chosen = picks.filter { it.included && it.supplier != null }
        val footer = findViewById<View>(R.id.listFooter)
        footer.visibility = if (canOrder) View.VISIBLE else View.GONE
        val suppliers = chosen.map { it.supplier!!.optInt("id") }.distinct().size
        findViewById<TextView>(R.id.listFooterNote).text = if (chosen.isEmpty()) "Nothing chosen" else
            "${chosen.size} ${if (chosen.size == 1) "product" else "products"} · $suppliers ${if (suppliers == 1) "supplier" else "suppliers"}"
        findViewById<Button>(R.id.listFooterButton).apply {
            text = if (suppliers > 1) "Make $suppliers orders" else "Make order"
            isEnabled = chosen.isNotEmpty()
            alpha = if (chosen.isEmpty()) 0.5f else 1f
        }
    }

    private fun editPick(p: Pick) {
        val r = p.row
        val packs = Packs.of(r)
        val sheet = Sheet(this).title(r.optString("name"), "Have ${packs.describe(r.optLong("sellable"))} · need about ${packs.describe(r.optLong("need"))}")
        val qty = Stepper(p.quantity, min = 1)
        val pack = sheet.packChips("Pack", packs, packs.byId(p.unitId)) { newPack ->
            // Keep roughly the same amount when switching between box and strip.
            val base = (packs.byId(p.unitId)?.multiplier ?: 1).toLong() * qty.read()
            qty.set(maxOf(1, Math.ceil(base.toDouble() / newPack.multiplier).toInt()))
        }
        sheet.section("Quantity"); sheet.body.addView(qty.view)
        var supplier = p.supplier
        sheet.section("Supplier")
        val supplierButton = button(supplier?.optString("name") ?: "Choose a supplier", ButtonKind.SECONDARY) {}
        supplierButton.setOnClickListener { pickSupplier { s -> supplier = s; supplierButton.text = s.optString("name") } }
        sheet.body.addView(supplierButton, lp(height = dp(52)))
        val error = sheet.errorLine()
        sheet.button("Order this", keepOpen = true) {
            if (supplier == null) return@button error.showError("Choose who to order it from.")
            if (qty.read() < 1) return@button error.showError("Enter a quantity.")
            p.included = true; p.quantity = qty.read(); p.unitId = pack()?.id ?: p.unitId; p.supplier = supplier
            sheet.dismiss(); renderSuggestions()
        }
        if (p.included) sheet.button("Don't order it now", ButtonKind.SECONDARY) { p.included = false; renderSuggestions() }
        sheet.show()
    }

    private fun createOrders() {
        val chosen = picks.filter { it.included && it.supplier != null }
        if (chosen.isEmpty()) return
        val suppliers = chosen.map { it.supplier!!.optInt("id") }.distinct().size
        confirm("Make ${if (suppliers == 1) "a draft order" else "$suppliers draft orders"}?",
            "${chosen.size} ${if (chosen.size == 1) "product" else "products"}" + (if (suppliers > 1) ", one order per supplier" else "") + ". Check, then send it to the supplier.", "Make orders") {
            working("Making orders…", "Not made") {
                val lines = JSONArray()
                chosen.forEach { p ->
                    lines.put(JSONObject().put("product_id", p.row.getInt("product_id")).put("supplier_id", p.supplier!!.getInt("id"))
                        .put("product_unit_id", p.unitId).put("quantity", p.quantity))
                }
                val orders = (api.post("/purchasing/suggestions/orders", JSONObject().put("lines", lines)) as JSONObject).optJSONArray("orders").objects()
                toast("${orders.size} draft ${if (orders.size == 1) "order" else "orders"} made")
                picks = emptyList()
                filter = "open"
                renderFilters()
                findViewById<View>(R.id.searchRow).visibility = View.VISIBLE
                content.removeAllViews()
                reload()
                if (orders.size == 1) showOrder(orders[0].getInt("id"))
            }
        }
    }
}
