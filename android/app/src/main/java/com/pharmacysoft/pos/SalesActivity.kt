package com.pharmacysoft.pos

import android.app.DatePickerDialog
import android.content.Intent
import android.content.res.ColorStateList
import android.os.Bundle
import android.text.InputType
import android.view.Gravity
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.TextView
import androidx.activity.result.contract.ActivityResultContracts
import androidx.lifecycle.lifecycleScope
import androidx.recyclerview.widget.LinearLayoutManager
import androidx.recyclerview.widget.RecyclerView
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import java.util.Calendar
import java.util.Date
import java.util.UUID

/**
 * A day's sales (own ones, or all with `sales:view`) as separate rows — sales plus, voids and
 * returns minus, each under its bill's number — with Net, Card and Cash on top (GET /sales/day).
 * Tap a row to open its bill: reprint, take items back (return), ask for a void. Scan a receipt's
 * barcode to open its bill.
 */
class SalesActivity : BaseActivity() {
    private val adapter = SalesAdapter()
    private lateinit var state: StateView
    private lateinit var dateButton: TextView
    private var date = Date()
    private var rows = listOf<JSONObject>()
    private var type: String? = null
    private val scanner = HardwareScanReceiver { openByNumber(it) }

    private val scanReceipt = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { r ->
        r.data?.getStringExtra(ScanActivity.EXTRA_CODE)?.let { openByNumber(it) }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setContentView(R.layout.activity_list)
        topBar(if (session.can("sales:view")) "Sales" else "My sales")
        addTopAction(R.drawable.ic_search, "Open a receipt by number") { typeReceipt() }
        addTopAction(R.drawable.ic_camera, "Scan a receipt") {
            scanReceipt.launch(Intent(this, ScanActivity::class.java).putExtra(ScanActivity.EXTRA_CONTINUOUS, false).putExtra(ScanActivity.EXTRA_PROMPT, "Scan the barcode on the receipt"))
        }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
        state = StateView(window.decorView)
        dateButton = findViewById(R.id.date)
        findViewById<View>(R.id.dateBar).visibility = View.VISIBLE
        findViewById<View>(R.id.prevDay).setOnClickListener { shiftDay(-1) }
        findViewById<View>(R.id.nextDay).setOnClickListener { shiftDay(1) }
        dateButton.setOnClickListener { pickDate() }
        findViewById<View>(R.id.filtersScroll).visibility = View.VISIBLE
        findViewById<RecyclerView>(R.id.list).apply {
            layoutManager = LinearLayoutManager(this@SalesActivity)
            adapter = this@SalesActivity.adapter
            itemAnimator = null
        }
        load()
    }

    override fun onResume() { super.onResume(); if (::state.isInitialized) scanner.register(this) }
    override fun onPause() { super.onPause(); scanner.unregister(this) }

    private val isToday get() = Time.ymd(date) == Time.ymd(Date())

    /** Counter staff (no sales:view) see today and the two days before; older bills by receipt number. */
    private val oldest: Date? get() = if (session.can("sales:view")) null
        else Calendar.getInstance(Time.KARACHI).apply { add(Calendar.DAY_OF_MONTH, -2); set(Calendar.HOUR_OF_DAY, 0); set(Calendar.MINUTE, 0) }.time

    private fun shiftDay(days: Int) {
        val c = Calendar.getInstance(Time.KARACHI).apply { time = date; add(Calendar.DAY_OF_MONTH, days) }
        if (c.time.after(Date()) && Time.ymd(c.time) != Time.ymd(Date())) return
        oldest?.let { if (Time.ymd(c.time) < Time.ymd(it)) { toast("Older bills: open them by receipt number"); return } }
        date = c.time
        load()
    }

    private fun pickDate() {
        val c = Calendar.getInstance(Time.KARACHI).apply { time = date }
        DatePickerDialog(this, { _, y, m, d ->
            date = Calendar.getInstance(Time.KARACHI).apply { set(y, m, d, 12, 0) }.time
            load()
        }, c.get(Calendar.YEAR), c.get(Calendar.MONTH), c.get(Calendar.DAY_OF_MONTH)).apply {
            datePicker.maxDate = System.currentTimeMillis()
            oldest?.let { datePicker.minDate = it.time }
        }.show()
    }

    private fun load() {
        dateButton.text = if (isToday) "Today · ${Time.dayLong(date)}" else Time.dayLong(date)
        findViewById<View>(R.id.nextDay).alpha = if (isToday) 0.3f else 1f
        if (adapter.itemCount == 0) state.loading("Loading sales…") else busy(true)
        lifecycleScope.launch {
            try {
                val res = api.get("/sales/day", mapOf("date" to Time.ymd(date))) as JSONObject
                rows = res.optJSONArray("rows").objects()
                showTotals(res.optJSONObject("totals") ?: JSONObject())
                showRows()
                busy(false)
                topSummary(null)
            } catch (e: Exception) {
                busy(false)
                if (handleAuth(e)) return@launch
                adapter.submit(emptyList())
                state.error(e) { load() }
            }
        }
    }

    /** Net, Card and Cash on top; then sales, voids, returns and any other method. */
    private fun showTotals(t: JSONObject) {
        val box = findViewById<LinearLayout>(R.id.stats)
        box.removeAllViews()
        box.orientation = LinearLayout.VERTICAL
        box.visibility = if (rows.isEmpty()) View.GONE else View.VISIBLE
        val pay = t.optJSONObject("payments") ?: JSONObject()
        val tiles = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        listOf("Net" to t.optLong("net"), "Card" to pay.optLong("card"), "Cash" to pay.optLong("cash")).forEachIndexed { i, (label, v) ->
            tiles.addView(LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                setBackgroundResource(R.drawable.card)
                setPadding(dp(12), dp(8), dp(12), dp(8))
                addView(text(label, 13f, R.color.muted))
                addView(text(rs(v), 18f, if (v < 0) R.color.danger else R.color.text, bold = true, money = true))
            }, lp(0, weight = 1f).apply { if (i > 0) marginStart = dp(8) })
        }
        box.addView(tiles)
        val others = (t.optJSONArray("methods").objects()).map { it.optString("method") to it.optString("label") }
            .filter { (m, _) -> m != "cash" && m != "card" && pay.optLong(m) != 0L }
            .joinToString("  ·  ") { (m, label) -> "$label ${rs(pay.optLong(m))}" }
        val line = "Sales ${rs(t.optLong("sales"))} (${t.optInt("sales_count")})" +
            (if (t.optInt("voids_count") > 0) "  ·  Voids ${rs(t.optLong("voids"))} (${t.optInt("voids_count")})" else "") +
            (if (t.optInt("returns_count") > 0) "  ·  Returns ${rs(t.optLong("returns"))} (${t.optInt("returns_count")})" else "") +
            (if (others.isNotEmpty()) "\n$others" else "")
        box.addView(text(line, 13f, R.color.muted).apply { setPadding(dp(2), dp(8), 0, 0) })
    }

    /** All rows, or one kind (filter chips with counts). */
    private fun showRows() {
        val filters = findViewById<LinearLayout>(R.id.filters)
        filters.removeAllViews()
        listOf(null to "All", "sale" to "Sales", "void" to "Voids", "return" to "Returns").forEach { (k, label) ->
            val n = if (k == null) rows.size else rows.count { it.optString("type") == k }
            if (k == null || n > 0) filters.addView(chip("$label $n", type == k) { type = k; showRows() })
        }
        val shown = if (type == null) rows else rows.filter { it.optString("type") == type }
        adapter.submit(shown)
        if (rows.isEmpty()) state.empty(R.drawable.ic_receipt_long, "No sales", if (isToday) "Bills made today show up here." else "No bills on this day.")
        else state.hide()
    }

    /** Type a receipt number (any day) — how counter staff reach an older bill for a return. */
    private fun typeReceipt() {
        val sheet = Sheet(this, centered = true).title("Open a receipt", "Type the number printed on the receipt — any day.")
        val number = field("e.g. IW-BR1-2612-14", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS, 30)
        sheet.body.addView(number)
        sheet.buttonPair("Cancel", "Open") {
            val n = number.text.toString().trim()
            if (n.isEmpty()) { toast("Type the receipt number"); return@buttonPair }
            openByNumber(n)
        }
        sheet.show()
        number.requestFocus()
    }

    private fun openByNumber(number: String) {
        lifecycleScope.launch {
            try {
                showSale((api.get("/sales/find", mapOf("number" to number.trim())) as JSONObject))
            } catch (e: Exception) {
                fail("Bill not found", e)
            }
        }
    }

    private fun open(id: Int) {
        lifecycleScope.launch {
            busy(true)
            try {
                showSale(api.get("/sales/$id") as JSONObject)
            } catch (e: Exception) {
                fail("Couldn't open the bill", e)
            } finally {
                busy(false)
            }
        }
    }

    // ── One bill ──

    private fun showSale(s: JSONObject) {
        val id = s.getInt("id")
        val number = s.optString("number")
        val voided = !s.isNull("voided_at")
        val pendingVoid = s.optJSONObject("void_request")
        val returns = s.optJSONArray("returns").objects()
        val sameDay = Time.ymd(Time.parse(s.optString("created_at")) ?: Date()) == Time.ymd(Date())
        val sheet = Sheet(this).title("$number · ${rs(s.optLong("total"))}",
            listOfNotNull(Time.shortDayClock(s.optString("created_at")), s.optStringOrNull("cashier"), s.optJSONObject("customer")?.optString("name"), s.optStringOrNull("patient_name")?.let { "Patient $it" }).joinToString(" · "))

        if (voided) sheet.body.addView(pill("VOIDED", R.color.danger, R.color.danger_soft))
        else if (pendingVoid != null) sheet.body.addView(pill("Void requested: ${pendingVoid.optString("reason")}", R.color.warning, R.color.warning_soft))

        s.optJSONArray("lines").objects().forEach { l ->
            val unit = l.optJSONObject("unit")
            val returned = l.optLong("returned_qty")
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; setPadding(0, dp(8), 0, dp(8)) }
            val left = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
            left.addView(text(l.optJSONObject("product")?.optString("name") ?: "", 15f, bold = true))
            left.addView(text("${trimQty(l.optDouble("quantity"))} ${unit?.optString("name")} × ${rs(l.optLong("unit_price"))}" +
                (l.optDouble("discount_percent").takeIf { it > 0 }?.let { " -${trimQty(it)}%" } ?: "") +
                (if (returned > 0) " · ${returned} of ${l.optLong("base_qty")} returned" else ""), 13f, R.color.muted))
            row.addView(left, lp(0, weight = 1f))
            row.addView(text(rs(l.optLong("total")), 15f, bold = true, money = true))
            sheet.body.addView(row)
        }
        s.optJSONArray("payments").objects().forEach { p ->
            sheet.body.addView(text("${p.optString("label")}: ${rs(p.optLong("amount"))}" + (p.optStringOrNull("reference")?.let { " ($it)" } ?: ""), 14f, R.color.muted))
        }
        returns.forEach { r -> sheet.body.addView(text("Return ${r.optString("number")}: ${rs(r.optLong("total"))} · ${r.optString("user")}", 14f, R.color.warning)) }

        sheet.button("Reprint receipt", ButtonKind.SECONDARY) { printReceipt(id, reprint = true) }
        if (!voided && (session.can("sales:return") || session.can("sales:return-approve") || session.can("sales:create"))) {
            sheet.button(if (session.can("sales:return-approve")) "Take items back (return)" else "Ask to take items back", ButtonKind.SECONDARY) { startReturn(s) }
        }
        if (!voided && pendingVoid == null && returns.isEmpty() && sameDay && (session.can("sales:create") || session.can("sales:void-approve"))) {
            sheet.button(if (session.can("sales:void-approve")) "Void this bill" else "Ask to void this bill", ButtonKind.DANGER_QUIET) { askVoid(id, number) }
        }
        sheet.show()
    }

    private fun pill(label: String, color: Int, soft: Int) = statusPill(label, color, soft).apply {
        layoutParams = lp(ViewGroup.LayoutParams.WRAP_CONTENT).apply { bottomMargin = dp(6) }
    }

    private fun trimQty(d: Double) = if (d % 1.0 == 0.0) d.toLong().toString() else d.toString()

    private fun askVoid(id: Int, number: String) {
        val approver = session.can("sales:void-approve")
        val sheet = Sheet(this, centered = true).title(if (approver) "Void $number?" else "Ask to void $number",
            if (approver) "The stock goes back and the bill leaves today's takings." else "A manager approves it. Only today's bills, before the drawer is closed.")
        val reason = field("Reason", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 255)
        sheet.body.addView(reason)
        sheet.buttonPair("Back", if (approver) "Void" else "Send", ButtonKind.DANGER) {
            val text = reason.text.toString().trim()
            if (text.isEmpty()) { toast("Give a reason"); return@buttonPair }
            lifecycleScope.launch {
                try {
                    val res = api.post("/sales/$id/void-requests", JSONObject().put("reason", text)) as JSONObject
                    toast(if (res.optString("status") == "approved") "$number voided" else "Void request sent")
                    load()
                } catch (e: Exception) {
                    fail("Not voided", e)
                }
            }
        }
        sheet.show()
        reason.requestFocus()
    }

    /**
     * Choose what comes back; stock returns to the batches it was sold from. Without return approval
     * it is sent to a manager (POST return-requests) and nothing moves until they approve.
     */
    private fun startReturn(s: JSONObject) {
        val id = s.getInt("id")
        val direct = session.can("sales:return-approve")
        val sheet = Sheet(this).title("Return from ${s.optString("number")}",
            if (direct) "Choose what the customer brings back. The refund is worked out by the server." else "Choose what comes back. A manager approves it — give the refund only after that.")
        val picks = mutableListOf<Triple<Int, Long, () -> Long>>() // sale_item_id, max base qty, chosen base qty
        s.optJSONArray("lines").objects().forEach { l ->
            val remaining = l.optLong("base_qty") - l.optLong("returned_qty")
            if (remaining <= 0) return@forEach
            val unit = l.optJSONObject("unit")
            val mult = unit?.optLong("multiplier")?.coerceAtLeast(1) ?: 1L
            // Whole packs unless part of a pack is left (e.g. loose tablets already returned).
            val step = if (remaining % mult == 0L) mult else 1L
            val stepName = if (step == mult) unit?.optString("name") ?: "" else "loose"
            var chosen = 0L
            val qty = text("0", 18f, bold = true, money = true).apply { gravity = Gravity.CENTER; minWidth = dp(40) }
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL; setPadding(0, dp(8), 0, dp(8)) }
            val left = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
            left.addView(text(l.optJSONObject("product")?.optString("name") ?: "", 15f, bold = true))
            left.addView(text("Up to ${remaining / step} $stepName", 13f, R.color.muted))
            row.addView(left, lp(0, weight = 1f))
            fun step(delta: Long) { chosen = (chosen + delta * step).coerceIn(0, remaining - remaining % step); qty.text = (chosen / step).toString() }
            row.addView(stepIcon(R.drawable.ic_remove) { step(-1) })
            row.addView(qty)
            row.addView(stepIcon(R.drawable.ic_add) { step(1) })
            sheet.body.addView(row)
            picks += Triple(l.getInt("id"), remaining) { chosen }
        }
        if (picks.isEmpty()) { showError("Nothing to return", "Everything on this bill has been returned already."); return }
        sheet.body.addView(label(if (direct) "Reason (optional)" else "Reason"))
        val reason = field("e.g. Wrong medicine", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 255)
        sheet.body.addView(reason)
        val ref = UUID.randomUUID().toString()
        sheet.button(if (direct) "Take back and refund" else "Ask for approval", keepOpen = true) {
            val items = JSONArray()
            picks.forEach { (lineId, _, chosen) -> chosen().takeIf { it > 0 }?.let { items.put(JSONObject().put("sale_item_id", lineId).put("base_qty", it)) } }
            if (items.length() == 0) { toast("Choose what comes back"); return@button }
            if (!direct && reason.text.toString().trim().length < 3) { toast("Give a reason"); return@button }
            lifecycleScope.launch {
                try {
                    val body = JSONObject().put("client_ref", ref).put("items", items)
                    reason.text.toString().trim().takeIf { it.isNotEmpty() }?.let { body.put("reason", it) }
                    if (!direct) {
                        val res = api.post("/sales/$id/return-requests", body) as JSONObject
                        sheet.dismiss()
                        Sheet(this@SalesActivity, centered = true).title("Sent for approval")
                            .message("About ${rs(res.optLong("amount"))} to refund. Give it to the customer only after a manager approves — you'll see it under ☰ → Void & return requests.").apply { button("OK") }.show()
                        return@launch
                    }
                    val res = api.post("/sales/$id/returns", body) as JSONObject
                    sheet.dismiss()
                    Sheet(this@SalesActivity, centered = true).title("Return ${res.optString("number")}")
                        .message("Refund ${rs(res.optLong("total"))} · ${methodLabel(res.optString("refund_method"))}").apply { button("OK") }.show()
                    load()
                } catch (e: Exception) {
                    fail("Return not saved", e)
                }
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    private fun stepIcon(icon: Int, onClick: () -> Unit) = ImageView(this).apply {
        setImageResource(icon)
        scaleType = ImageView.ScaleType.CENTER
        imageTintList = ColorStateList.valueOf(getColor(R.color.text))
        setBackgroundResource(R.drawable.btn_secondary)
        setOnClickListener { onClick() }
        layoutParams = LinearLayout.LayoutParams(dp(44), dp(40))
    }

    private inner class SalesAdapter : RecyclerView.Adapter<SalesAdapter.Holder>() {
        private var sales = listOf<JSONObject>()

        fun submit(list: List<JSONObject>) { sales = list; notifyDataSetChanged() }

        inner class Holder(v: View) : RecyclerView.ViewHolder(v) {
            val title: TextView = v.findViewById(R.id.title)
            val items: TextView = v.findViewById(R.id.items)
            val amount: TextView = v.findViewById(R.id.amount)
            val status: TextView = v.findViewById(R.id.status)
        }

        override fun onCreateViewHolder(parent: ViewGroup, viewType: Int) =
            Holder(LayoutInflater.from(parent.context).inflate(R.layout.item_sale, parent, false).also { Fonts.apply(it) })

        override fun getItemCount() = sales.size

        override fun onBindViewHolder(h: Holder, position: Int) {
            val s = sales[position]
            val kind = s.optString("type")
            val pay = s.optJSONObject("payments") ?: JSONObject()
            val payText = pay.keys().asSequence().map { m -> "${methodLabel(m)} ${rs(pay.optLong(m))}" }.joinToString(" + ")
            h.title.text = "${s.optString("number")}  ·  ${Time.clock(s.optString("at"))}"
            h.items.text = listOfNotNull(
                s.optStringOrNull("return_number"),
                "${s.optInt("items")} item${if (s.optInt("items") == 1) "" else "s"}", payText.ifEmpty { null },
                s.optStringOrNull("customer"),
                if (session.can("sales:view")) s.optStringOrNull("cashier") else null,
            ).joinToString(" · ")
            val amount = s.optLong("amount")
            h.amount.text = rs(amount)
            h.amount.alpha = 1f
            h.amount.setTextColor(getColor(if (amount < 0) R.color.danger else R.color.text))
            val (label, color, soft) = when (kind) {
                "void" -> Triple("Void", R.color.danger, R.color.danger_soft)
                "return" -> Triple("Return", R.color.warning, R.color.warning_soft)
                else -> Triple(null, 0, 0)
            }
            h.status.visibility = if (label == null) View.GONE else View.VISIBLE
            if (label != null) {
                h.status.text = label
                h.status.setTextColor(getColor(color))
                h.status.backgroundTintList = ColorStateList.valueOf(getColor(soft))
            }
            h.itemView.setOnClickListener { open(s.getInt("sale_id")) }
        }
    }
}
