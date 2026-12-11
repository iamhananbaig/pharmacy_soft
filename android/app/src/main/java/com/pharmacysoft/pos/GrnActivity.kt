package com.pharmacysoft.pos

import android.app.DatePickerDialog
import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.View
import android.widget.LinearLayout
import android.widget.ScrollView
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import org.json.JSONObject
import java.util.Calendar
import java.util.Locale

/**
 * One goods-received note (GRN). A draft is filled by scanning the packs off the
 * supplier's delivery (a 2D code fills batch and expiry; the rate defaults to the order or
 * the supplier's last price), then posted: stock in, supplier balance up. Posted ones are
 * read only and can be reversed while nothing has touched their batches.
 */
class GrnActivity : ScanDocActivity() {
    private var grnId = 0
    private var grn: JSONObject? = null
    private val scanLock = Mutex()

    private val canReceive get() = session.can("purchases:receive")
    private val isDraft get() = grn?.optString("status") == "draft" && canReceive

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        grnId = intent.getIntExtra(EXTRA_ID, 0)
        setUpDoc("Goods received")
        state.loading("Loading…")
        load()
    }

    private fun load() {
        lifecycleScope.launch {
            try {
                render(api.get("/grns/$grnId") as JSONObject)
            } catch (e: Exception) {
                if (!handleAuth(e)) state.error(e) { state.loading("Loading…"); load() }
            }
        }
    }

    private fun render(g: JSONObject, focusLine: Int? = null) {
        grn = g
        state.hide()
        val status = g.optString("status")
        topBar(g.optString("number"), back = true)
        topSummary(listOfNotNull(statusOf(status).label, g.optJSONObject("purchase_order")?.optString("number")?.let { "for $it" }).joinToString(" · "))
        val actions = findViewById<LinearLayout>(R.id.actions)
        actions.removeAllViews()
        if (isDraft) addTopAction(R.drawable.ic_delete, "Discard draft") { discard() }
        if (status == "posted" && canReceive) addTopAction(R.drawable.ic_return, "Reverse") { reverse() }

        val invoice = g.optStringOrNull("supplier_invoice_no")
        // Goods can come before the invoice: post now, add the invoice when it arrives.
        val pending = g.optBoolean("invoice_pending")
        header(
            g.optJSONObject("supplier")?.optString("name").orEmpty(),
            listOf(
                invoice?.let { "Invoice $it" } ?: when {
                    isDraft -> "No invoice number yet — tap to add (or post and add it later)"
                    pending && canReceive -> "Invoice pending — tap to add it"
                    else -> "Invoice pending"
                },
                if (invoice != null) Dates.day(g.optStringOrNull("invoice_date")).orEmpty() else "",
            ).filter { it.isNotEmpty() }.joinToString(" · "),
            when {
                isDraft -> ::editHeader
                status == "posted" && canReceive -> ::addInvoice
                else -> null
            },
        )
        showScanBox(isDraft)

        content.removeAllViews()
        val lines = g.optJSONArray("lines").objects()
        val errors = g.optJSONArray("errors").strings()
        val warnings = g.optJSONArray("warnings").strings()
        val shownErrors = if (lines.isEmpty()) emptyList() else errors // "No items yet" is the empty message below
        if (isDraft && (shownErrors.isNotEmpty() || warnings.isNotEmpty())) {
            content.addView(listCard(if (shownErrors.isNotEmpty()) "Fix before posting" else "Check before posting", emptyList(),
                problems = shownErrors.map { it to true } + warnings.map { it to false }, onClick = null))
        }
        if (lines.isEmpty()) {
            content.addView(text(if (isDraft) "Scan the first pack, or type its name above." else "No items.", 16f, R.color.muted).apply {
                gravity = android.view.Gravity.CENTER; setPadding(dp(16), dp(48), dp(16), dp(48))
            })
        }
        var focusView: View? = null
        lines.forEach { line ->
            val card = lineCard(line)
            if (line.optInt("id") == focusLine) {
                focusView = card
                card.setBackgroundResource(R.drawable.tile_selected)
            }
            content.addView(card)
        }
        if (lines.isNotEmpty()) content.addView(totalsCard(g))
        if (status != "draft") {
            val who = listOfNotNull(
                g.optStringOrNull("posted_at")?.let { "Posted ${Dates.stamp(it)}" + (g.optStringOrNull("posted_by")?.let { b -> " by $b" } ?: "") },
                g.optStringOrNull("reversed_at")?.let { "Reversed ${Dates.stamp(it)}" },
            )
            if (who.isNotEmpty()) content.addView(text(who.joinToString("\n"), 14f, R.color.muted).apply { setPadding(dp(4), dp(8), 0, 0) })
        }
        focusView?.let { v -> findViewById<ScrollView>(R.id.scroll).post { findViewById<ScrollView>(R.id.scroll).smoothScrollTo(0, (v.top - dp(12)).coerceAtLeast(0)) } }

        val count = lines.size
        footer("$count ${if (count == 1) "line" else "lines"}", rs(g.optLong("total")),
            if (isDraft) "Post" else null) { post() }
        footerButton.alpha = if (errors.isEmpty() && count > 0) 1f else 0.55f
    }

    private fun lineCard(line: JSONObject): LinearLayout {
        val product = line.optJSONObject("product")
        val unit = line.optJSONObject("unit")?.optString("name").orEmpty()
        val bonus = line.optInt("bonus_qty")
        val rate = line.optLongOrNull("unit_cost")
        val discount = line.optDouble("discount_percent", 0.0)
        val batch = line.optStringOrNull("batch_no")
        val expiry = Dates.expiry(line.optStringOrNull("expiry_date"))
        val details = listOf(
            "${line.optInt("quantity")} $unit" + if (bonus > 0) " + $bonus free" else "",
            listOfNotNull(batch?.let { "Batch $it" } ?: "No batch no.", expiry?.let { "Exp $it" } ?: "No expiry", line.optStringOrNull("rack")?.let { "Rack $it" }).joinToString(" · "),
            listOfNotNull(rate?.let { "${rs(it)} per $unit" } ?: "No rate", discount.takeIf { it > 0 }?.let { "${fmtPercent(it)}% off" },
                line.optLongOrNull("mrp")?.let { "MRP ${rs(it)}" }).joinToString(" · "),
        )
        val priceNote = sellingNote(line)
        val problems = line.optJSONArray("errors").strings().map { it to true } + line.optJSONArray("warnings").strings().map { it to false } +
            listOfNotNull(priceNote?.let { it to false })
        return listCard(product?.optString("name").orEmpty(), details, rs(line.optLong("amount")), problems = problems,
            onClick = when {
                isDraft -> ({ editLine(line) })
                priceNote != null && session.can("prices:edit") && grn?.optString("status") == "posted" -> ({ priceSheet(line) })
                else -> null
            })
    }

    private fun totalsCard(g: JSONObject) = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        setBackgroundResource(R.drawable.card)
        setPadding(dp(14), dp(10), dp(14), dp(10))
        val discount = g.optLong("discount")
        val charges = g.optLong("other_charges")
        if (discount > 0 || charges > 0) addView(keyValue("Items", rs(g.optLong("subtotal"))))
        if (discount > 0) addView(keyValue("Invoice discount", "−" + rs(discount)))
        if (charges > 0) addView(keyValue("Other charges", rs(charges)))
        addView(keyValue("Total", rs(g.optLong("total")), strong = true))
        layoutParams = lp().apply { topMargin = dp(4) }
    }

    // ── Scan / search ──

    override fun onCode(code: String, fromCamera: Boolean) {
        if (!isDraft) return
        lifecycleScope.launch {
            scanLock.withLock {
                try {
                    val res = api.post("/grns/$grnId/items", JSONObject().put("code", code)) as JSONObject
                    val g = res.getJSONObject("grn")
                    val id = res.optInt("item_id")
                    render(g, id)
                    val line = g.optJSONArray("lines").objects().firstOrNull { it.optInt("id") == id }
                    val name = line?.optJSONObject("product")?.optString("name").orEmpty()
                    val unit = line?.optJSONObject("unit")?.optString("name").orEmpty()
                    val msg = if (res.optBoolean("merged")) "$name: now ${line?.optInt("quantity")} $unit" else "Added $name ($unit)"
                    showMessage(msg, error = false)
                    if (fromCamera) ScanBus.reply(true, msg)
                    // A new line from a hand scan: ask for quantity, batch and rate straight away.
                    if (!fromCamera && !res.optBoolean("merged") && line != null) editLine(line)
                } catch (e: Exception) {
                    if (handleAuth(e)) return@withLock
                    val msg = if (e is ApiException && e.status == 404) unknownBarcode(e.body?.optStringOrNull("barcode") ?: code, fromCamera) { onCode(code, fromCamera = false) } else e.message ?: "Not added"
                    showMessage(msg)
                    if (fromCamera) ScanBus.reply(false, msg)
                }
            }
        }
    }

    override fun onProduct(product: JSONObject) {
        if (!isDraft) return
        working("Adding…", "Not added") {
            val res = api.post("/grns/$grnId/items", JSONObject().put("product_id", product.getInt("id"))) as JSONObject
            val g = res.getJSONObject("grn")
            render(g, res.optInt("item_id"))
            g.optJSONArray("lines").objects().firstOrNull { it.optInt("id") == res.optInt("item_id") }?.let { editLine(it) }
        }
    }

    // ── Editing ──

    private fun editLine(line: JSONObject) {
        val product = line.optJSONObject("product")
        val packs = Packs.of(product)
        val sheet = Sheet(this).title(product?.optString("name").orEmpty(), line.optStringOrNull("rack")?.let { "Rack $it" })
        var rateLabel: android.widget.TextView? = null
        var mrpLabel: android.widget.TextView? = null
        val pack = sheet.packChips("Pack", packs, packs.byId(line.optJSONObject("unit")?.optInt("id") ?: 0)) { p ->
            rateLabel?.text = "Rate per ${p.name} (Rs.)"; mrpLabel?.text = "MRP per ${p.name} (Rs.)"
        }
        if (canAddProduct) product?.optIntOrNull("id")?.let { pid ->
            sheet.body.addView(text("Edit product (packs, barcodes, prices)", 14f, R.color.primary, bold = true).apply {
                setPadding(0, 0, 0, dp(4))
                setOnClickListener { sheet.dismiss(); editProduct(pid) { load() } }
            })
        }
        val qty = Stepper(line.optInt("quantity"))
        val bonus = Stepper(line.optInt("bonus_qty"))
        sheet.section("Quantity paid for"); sheet.body.addView(qty.view)
        sheet.section("Free (bonus)"); sheet.body.addView(bonus.view)
        val batch = field("Batch no.", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS, 50).apply { setText(line.optStringOrNull("batch_no").orEmpty()) }
        val expiry = expiryField(line.optStringOrNull("expiry_date"))
        sheet.pair("Batch no." to batch, "Expiry" to expiry)
        val rate = moneyField(line.optLongOrNull("unit_cost"))
        val discount = field("0", InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_FLAG_DECIMAL, 6).apply {
            line.optDouble("discount_percent", 0.0).takeIf { it > 0 }?.let { setText(fmtPercent(it)) }
        }
        val unitName = pack()?.name ?: "pack"
        sheet.pair("Rate per $unitName (Rs.)" to rate, "Discount %" to discount)
        rateLabel = ((sheet.body.getChildAt(sheet.body.childCount - 1) as LinearLayout).getChildAt(0) as LinearLayout).getChildAt(0) as android.widget.TextView
        val mrp = moneyField(line.optLongOrNull("mrp"))
        mrpLabel = label("MRP per $unitName (Rs.)").also { sheet.body.addView(it) }
        sheet.body.addView(mrp)
        val amount = keyValue("Amount", "", strong = true).apply { setPadding(0, dp(14), 0, 0) }
        sheet.body.addView(amount)
        fun preview() {
            val r = rate.paisa().getOrNull() ?: 0L
            val d = discount.text.toString().toDoubleOrNull()?.coerceIn(0.0, 100.0) ?: 0.0
            (amount.getChildAt(1) as android.widget.TextView).text = rs(Math.round(qty.read() * r * (1 - d / 100)))
        }
        val watcher = object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) = preview()
        }
        listOf(qty.input, rate, discount).forEach { it.addTextChangedListener(watcher) }
        preview()
        val error = sheet.errorLine()

        sheet.button("Save", keepOpen = true) {
            val exp = expiry.text.toString().trim()
            val expYmd = if (exp.isEmpty()) "" else Dates.parseExpiry(exp)
            val rateP = rate.paisa()
            val mrpP = mrp.paisa()
            val disc = discount.text.toString().trim().ifEmpty { "0" }.toDoubleOrNull()
            when {
                qty.read() + bonus.read() <= 0 -> return@button error.showError("Enter a quantity, or remove the line.")
                expYmd == null -> return@button error.showError("Expiry like 06/2027 or 30/06/2027.")
                rateP.isFailure -> return@button error.showError("The rate must be an amount, e.g. 120 or 85.50.")
                disc == null || disc < 0 || disc > 100 -> return@button error.showError("Discount is a % from 0 to 100.")
                mrpP.isFailure -> return@button error.showError("MRP must be an amount.")
            }
            val body = JSONObject()
                .put("product_unit_id", pack()?.id ?: line.optJSONObject("unit")?.optInt("id"))
                .put("quantity", qty.read()).put("bonus_qty", bonus.read())
                .put("batch_no", batch.text.toString().trim()).put("expiry", expYmd)
                .put("unit_cost", rateP.getOrNull() ?: JSONObject.NULL).put("discount_percent", disc)
                .put("mrp", mrpP.getOrNull() ?: JSONObject.NULL)
            hideKeyboard()
            working("Saving…") {
                render(api.put("/grns/$grnId/items/${line.getInt("id")}", body) as JSONObject, line.getInt("id"))
                sheet.dismiss()
            }
        }
        sheet.button("Another batch of this product", ButtonKind.SECONDARY) { splitLine(line) }
        if (sellingNote(line) != null && session.can("prices:edit")) sheet.button("Selling price…", ButtonKind.SECONDARY) { priceSheet(line) }
        sheet.button("Remove line", ButtonKind.DANGER_QUIET) {
            confirm("Remove ${product?.optString("name")}?", "The line comes off this receipt.", "Remove", danger = true) {
                working("Removing…") { render(api.delete("/grns/$grnId/items/${line.getInt("id")}") as JSONObject) }
            }
        }
        sheet.show()
    }

    private fun editHeader() {
        val g = grn ?: return
        val sheet = Sheet(this).title("Supplier invoice", g.optJSONObject("supplier")?.optString("name"))
        val number = sheet.textInput("Invoice number", g.optStringOrNull("supplier_invoice_no"), "As printed on the bill",
            InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS)
        var date = g.optStringOrNull("invoice_date") ?: Time.ymd(java.util.Date())
        sheet.section("Invoice date")
        val dateButton = button(Dates.day(date) ?: date, ButtonKind.SECONDARY) {}
        dateButton.setOnClickListener {
            val c = Calendar.getInstance(Time.KARACHI)
            date.split('-').mapNotNull { it.toIntOrNull() }.takeIf { it.size == 3 }?.let { c.set(it[0], it[1] - 1, it[2]) }
            DatePickerDialog(this, { _, y, m, d ->
                date = String.format(Locale.US, "%04d-%02d-%02d", y, m + 1, d)
                dateButton.text = Dates.day(date)
            }, c.get(Calendar.YEAR), c.get(Calendar.MONTH), c.get(Calendar.DAY_OF_MONTH)).apply { datePicker.maxDate = System.currentTimeMillis() }.show()
        }
        sheet.body.addView(dateButton, lp(height = dp(52)))
        val discount = moneyField(g.optLong("discount").takeIf { it > 0 })
        val charges = moneyField(g.optLong("other_charges").takeIf { it > 0 })
        sheet.pair("Invoice discount (Rs.)" to discount, "Other charges (Rs.)" to charges)
        val notes = sheet.textInput("Notes", g.optStringOrNull("notes"), "Optional", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 500)
        val error = sheet.errorLine()
        sheet.button("Save", keepOpen = true) {
            val d = discount.paisa()
            val c = charges.paisa()
            if (d.isFailure || c.isFailure) return@button error.showError("Discount and charges must be amounts.")
            hideKeyboard()
            working("Saving…") {
                render(api.put("/grns/$grnId", JSONObject()
                    .put("supplier_invoice_no", number.text.toString().trim().ifEmpty { JSONObject.NULL })
                    .put("invoice_date", date)
                    .put("discount", d.getOrNull() ?: 0).put("other_charges", c.getOrNull() ?: 0)
                    .put("notes", notes.text.toString().trim().ifEmpty { JSONObject.NULL })) as JSONObject)
                sheet.dismiss()
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    /** What the line says about the selling price here (new MRP, below cost, no price), or null. */
    private fun sellingNote(line: JSONObject): String? {
        val s = line.optJSONObject("selling") ?: return null
        val price = s.optLongOrNull("price")
        return when (s.optStringOrNull("status")) {
            "mrp_differs" -> "New MRP ${rs(s.optLong("mrp"))} · you sell at ${rs(price ?: 0)}"
            "below_cost" -> "Selling price ${rs(price ?: 0)} is not above the cost ${rs(s.optLong("cost"))}"
            "no_price" -> "No selling price yet" + (s.optLongOrNull("mrp")?.let { " · MRP ${rs(it)}" } ?: "")
            else -> null
        }
    }

    /** Sell this pack at the new MRP (the branch's own list if it prices it, else the main list). */
    private fun priceSheet(line: JSONObject) {
        val s = line.optJSONObject("selling") ?: return
        val mrp = line.optLongOrNull("mrp")
        val unitId = line.optJSONObject("unit")?.optInt("id") ?: return
        val sheet = Sheet(this, centered = true).title(line.optJSONObject("product")?.optString("name").orEmpty(), sellingNote(line))
        if (mrp != null && mrp > 0 && s.optString("status") != "below_cost") {
            sheet.button("Sell at ${rs(mrp)}") {
                working("Saving the price…", "Price not changed") {
                    api.put("/price-lists/${s.optInt("set_on_list_id")}/items", JSONObject().put("items",
                        org.json.JSONArray().put(JSONObject().put("product_unit_id", unitId).put("price", mrp))))
                    toast("Selling price set to ${rs(mrp)}")
                    load()
                }
            }
        } else {
            sheet.message("Change the price on the web: Catalogue → Price lists.")
        }
        sheet.button("Close", ButtonKind.SECONDARY)
        sheet.show()
    }

    /** One delivery, two batches: some packs of this line move to a new line for the other batch. */
    private fun splitLine(line: JSONObject) {
        val have = line.optInt("quantity")
        val unit = line.optJSONObject("unit")?.optString("name").orEmpty()
        fun send(n: Int) = working("Adding a batch line…") {
            render(api.post("/grns/$grnId/items/${line.getInt("id")}/split", JSONObject().put("quantity", n)) as JSONObject)
            toast("New line: enter its batch no. and expiry")
        }
        if (have <= 1) { send(0); return }
        val sheet = Sheet(this, centered = true).title("Another batch", "$have $unit on this line. How many are from the other batch?")
        val qty = Stepper(have / 2)
        sheet.body.addView(qty.view)
        val error = sheet.errorLine()
        sheet.button("Split", keepOpen = true) {
            val n = qty.read()
            if (n < 1 || n >= have) return@button error.showError("Between 1 and ${have - 1}.")
            sheet.dismiss(); send(n)
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    /** The invoice came after the goods: its number and date on the posted receipt. */
    private fun addInvoice() {
        val g = grn ?: return
        val sheet = Sheet(this).title("Supplier invoice", "Stock and amounts stay as received — only the invoice is recorded.")
        val number = sheet.textInput("Invoice number", g.optStringOrNull("supplier_invoice_no"), "As printed on the bill",
            InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS)
        var date = if (g.optBoolean("invoice_pending")) Time.ymd(java.util.Date()) else g.optStringOrNull("invoice_date") ?: Time.ymd(java.util.Date())
        sheet.section("Invoice date")
        val dateButton = button(Dates.day(date) ?: date, ButtonKind.SECONDARY) {}
        dateButton.setOnClickListener {
            val c = Calendar.getInstance(Time.KARACHI)
            date.split('-').mapNotNull { it.toIntOrNull() }.takeIf { it.size == 3 }?.let { c.set(it[0], it[1] - 1, it[2]) }
            DatePickerDialog(this, { _, y, m, d ->
                date = String.format(Locale.US, "%04d-%02d-%02d", y, m + 1, d)
                dateButton.text = Dates.day(date)
            }, c.get(Calendar.YEAR), c.get(Calendar.MONTH), c.get(Calendar.DAY_OF_MONTH)).apply { datePicker.maxDate = System.currentTimeMillis() }.show()
        }
        sheet.body.addView(dateButton, lp(height = dp(52)))
        val error = sheet.errorLine()
        sheet.button("Save invoice", keepOpen = true) {
            val n = number.text.toString().trim()
            if (n.isEmpty()) return@button error.showError("Enter the invoice number.")
            hideKeyboard()
            working("Saving…") {
                val res = api.put("/grns/$grnId/invoice", JSONObject().put("supplier_invoice_no", n).put("invoice_date", date)) as JSONObject
                render(res)
                sheet.dismiss()
                toast(res.optStringOrNull("notice") ?: "Invoice saved")
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    // ── Post / discard / reverse ──

    private fun post() {
        val g = grn ?: return
        val lines = g.optJSONArray("lines").objects()
        val errors = g.optJSONArray("errors").strings() + lines.flatMap { l ->
            l.optJSONArray("errors").strings().map { "${l.optJSONObject("product")?.optString("name")}: $it" }
        }
        if (lines.isEmpty() || errors.isNotEmpty()) {
            Sheet(this, centered = true).title("Not ready to post").message(errors.ifEmpty { listOf("Add the items first.") }.joinToString("\n") { "• $it" })
                .apply { button("OK", ButtonKind.SECONDARY) }.show()
            return
        }
        val warnings = g.optJSONArray("warnings").strings() + lines.flatMap { it.optJSONArray("warnings").strings() }
        val supplier = g.optJSONObject("supplier")?.optString("name").orEmpty()
        val message = "Adds ${lines.size} ${if (lines.size == 1) "item" else "items"} to ${session.branch?.name ?: "this branch"}'s stock " +
            "and ${rs(g.optLong("total"))} to what you owe $supplier." +
            if (warnings.isNotEmpty()) "\n\nCheck first:\n" + warnings.distinct().take(6).joinToString("\n") { "• $it" } else ""
        confirm("Post ${g.optString("number")}?", message, "Post") {
            working("Posting…", "Not posted") {
                render(api.post("/grns/$grnId/post") as JSONObject)
                toast("Posted — stock added")
            }
        }
    }

    private fun discard() {
        val n = grn?.optJSONArray("lines")?.length() ?: 0
        confirm("Discard this draft?", (if (n == 0) "" else if (n == 1) "Its line is removed. " else "Its $n lines are removed. ") + "Nothing was added to stock yet.", "Discard", danger = true) {
            working("Discarding…", "Not discarded") {
                api.delete("/grns/$grnId")
                toast("Draft discarded")
                finish()
            }
        }
    }

    private fun reverse() {
        val sheet = Sheet(this).title("Reverse ${grn?.optString("number")}?",
            "Takes its stock back out and its amount off the supplier balance. Only possible while none of it has been sold, returned or adjusted.")
        val reason = sheet.textInput("Reason", "", "e.g. wrong supplier invoice", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 200)
        val error = sheet.errorLine()
        sheet.button("Reverse", ButtonKind.DANGER, keepOpen = true) {
            val r = reason.text.toString().trim()
            if (r.length < 3) return@button error.showError("Say why (at least 3 letters).")
            hideKeyboard()
            working("Reversing…", "Not reversed") {
                render(api.post("/grns/$grnId/reverse", JSONObject().put("reason", r)) as JSONObject)
                sheet.dismiss()
                toast("Reversed")
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    companion object {
        const val EXTRA_ID = "grn_id"

        fun open(context: Context, id: Int) = context.startActivity(Intent(context, GrnActivity::class.java).putExtra(EXTRA_ID, id))
    }
}

fun org.json.JSONArray?.strings(): List<String> =
    if (this == null) emptyList() else (0 until length()).mapNotNull { optString(it).takeIf { s -> s.isNotEmpty() } }

fun fmtPercent(v: Double): String = if (v == Math.floor(v)) v.toLong().toString() else String.format(Locale.US, "%.2f", v).trimEnd('0').trimEnd('.')
