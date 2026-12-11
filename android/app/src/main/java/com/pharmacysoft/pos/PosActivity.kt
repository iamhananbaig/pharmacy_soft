package com.pharmacysoft.pos

import android.content.Intent
import android.content.res.ColorStateList
import android.os.Bundle
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.Gravity
import android.view.KeyEvent
import android.view.View
import android.view.ViewGroup
import android.view.inputmethod.EditorInfo
import android.widget.Button
import android.widget.EditText
import android.widget.HorizontalScrollView
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/**
 * The till. Scan (camera, handheld scanner or a keyboard-mode scanner typing into the
 * search box) or search; the server prices every line (POST /sales/quote) and does the
 * sale (POST /sales) — the phone never decides prices or batches.
 */
class PosActivity : BaseActivity() {
    // Tablets get their own two-pane layout (layout-sw600dp/activity_pos.xml).
    override val tabletColumnDp = 0
    private lateinit var search: EditText
    private lateinit var cartView: LinearLayout
    private lateinit var cartScroll: ScrollView
    private lateinit var resultsScroll: ScrollView
    private lateinit var resultsView: LinearLayout
    private lateinit var emptyView: View
    private lateinit var messageView: TextView
    private lateinit var totalView: TextView
    private lateinit var countView: TextView
    private lateinit var payButton: Button
    private lateinit var customerView: TextView

    private val lines = mutableListOf<CartLine>()
    private var customer: CustomerRef? = null
    private var quote: Quote? = null
    private var quoteError: String? = null
    private var quoteJob: Job? = null
    private var searchJob: Job? = null
    private var results: List<PosProduct> = emptyList()
    /** Same for every retry of this bill, so a sale sent twice (bad network) is only made once. */
    private var clientRef = UUID.randomUUID().toString()
    private var paying = false
    /** A discount on the whole bill, spread over its lines by the server. */
    private var billDiscount: BillDiscount? = null
    /** A manager's approval asked for this bill's discount (DiscountRequest), and its last state. */
    private var approvalId: Int? = null
    private var approvalStatus: String? = null
    private var approvalJob: Job? = null
    private var heldCount = 0
    /** Packages picked for this bill, and automatic deals taken off it. */
    private val dealApply = mutableSetOf<Int>()
    private val dealSkip = mutableSetOf<Int>()
    private var dealResults: List<PosDeal> = emptyList()
    private var approverJob: Job? = null
    private var waitingApprovals = 0
    private val scanner = HardwareScanReceiver { code -> onScan(code) }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setContentView(R.layout.activity_pos)
        topBar(session.branch?.name ?: "POS", back = false)
        topSummary(session.userName)
        addTopAction(R.drawable.ic_receipt_long, "Bills on hold") { showHeld() }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }

        search = findViewById(R.id.search)
        cartView = findViewById(R.id.cart)
        cartScroll = findViewById(R.id.cartScroll)
        resultsScroll = findViewById(R.id.resultsScroll)
        resultsView = findViewById(R.id.results)
        emptyView = findViewById(R.id.empty)
        messageView = findViewById(R.id.message)
        totalView = findViewById(R.id.total)
        countView = findViewById(R.id.itemsCount)
        payButton = findViewById(R.id.pay)
        customerView = findViewById(R.id.customer)

        findViewById<View>(R.id.camera).setOnClickListener {
            openCamera("Scan each pack — the camera stays open")
        }
        customerView.setOnClickListener { chooseCustomer() }
        payButton.setOnClickListener {
            when {
                approvalStatus == "pending" -> approvalWaiting()
                quote?.needsApproval == true -> askApproval()
                else -> checkout()
            }
        }

        search.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) = scheduleSearch(s?.toString().orEmpty())
        })
        // Enter: a code is looked up; text adds the first result (as on the web till).
        search.setOnEditorActionListener { _, actionId, event ->
            val enter = actionId == EditorInfo.IME_ACTION_SEARCH || actionId == EditorInfo.IME_ACTION_DONE ||
                (event?.keyCode == KeyEvent.KEYCODE_ENTER && event.action == KeyEvent.ACTION_DOWN)
            if (enter) submitSearch()
            enter
        }
        search.setOnKeyListener { _, keyCode, event ->
            if (keyCode == KeyEvent.KEYCODE_ENTER && event.action == KeyEvent.ACTION_UP) { submitSearch(); true } else keyCode == KeyEvent.KEYCODE_ENTER
        }

        // Camera scans arrive here while the camera screen is open on top.
        onCameraScan { onScan(it, fromCamera = true) }

        render()
        lifecycleScope.launch {
            try { loadTill() } catch (e: Exception) { if (handleAuth(e)) return@launch }
        }
        checkForUpdates(manual = false)
    }

    override fun onResume() {
        super.onResume()
        if (::search.isInitialized) scanner.register(this)
        if (::search.isInitialized) { refreshHeldCount(); watchApprovals() }
    }

    override fun onPause() {
        super.onPause()
        scanner.unregister(this)
        approverJob?.cancel()
    }

    @Deprecated("Back closes the search results first")
    override fun onBackPressed() {
        if (resultsScroll.visibility == View.VISIBLE) { search.setText(""); return }
        @Suppress("DEPRECATION") super.onBackPressed()
    }

    // ── Scan & search ──

    private fun looksLikeCode(s: String) = s.length >= 6 && (s.all { it.isDigit() } || s.startsWith("]") || s.contains('\u001d') || s.startsWith("(01)"))

    private fun submitSearch() {
        val q = search.text.toString().trim()
        if (q.isEmpty()) return
        if (looksLikeCode(q)) { search.setText(""); onScan(q); return }
        searchJob?.cancel()
        lifecycleScope.launch {
            try {
                val found = results.ifEmpty { fetchResults(q) }
                val first = found.firstOrNull() ?: return@launch showMessage("No medicine matches “$q”.")
                addLine(first, first.defaultUnit, null)
                search.setText("")
            } catch (e: Exception) {
                if (!handleAuth(e)) showMessage(e.message)
            }
        }
    }

    private fun scheduleSearch(text: String) {
        searchJob?.cancel()
        val q = text.trim()
        if (q.length < 2 || looksLikeCode(q)) { results = emptyList(); dealResults = emptyList(); renderResults(); return }
        searchJob = lifecycleScope.launch {
            delay(250)
            try {
                results = fetchResults(q)
                renderResults()
            } catch (e: Exception) {
                if (!handleAuth(e) && e is ApiException && e.status != 0) showMessage(e.message)
            }
        }
    }

    private suspend fun fetchResults(q: String): List<PosProduct> {
        val res = api.get("/pos/search", mapOf("q" to q, "customer_id" to customer?.id)) as JSONObject
        dealResults = res.optJSONArray("deals").objects().map { PosDeal.from(it) }
        return res.optJSONArray("items").objects().map { PosProduct.from(it) }
    }

    private fun dealsJson(): JSONObject = JSONObject().put("apply", JSONArray(dealApply.toList())).put("skip", JSONArray(dealSkip.toList()))

    /** A deal picked from the search: its items go on the bill and it applies to this bill. */
    private fun addDeal(d: PosDeal) {
        hideMessage()
        for ((p, unitId, qty) in d.lines) {
            val unit = p.units.firstOrNull { it.id == unitId } ?: continue
            val existing = lines.firstOrNull { it.unit.id == unitId && it.batch == null }
            if (existing != null) existing.quantity = maxOf(existing.quantity, qty) else lines.add(0, CartLine(p, unit, qty))
        }
        dealApply += d.id; dealSkip -= d.id
        search.setText("")
        results = emptyList(); dealResults = emptyList()
        renderResults()
        changed()
        toast("${d.name} added")
    }

    private fun setDeal(id: Int, auto: Boolean, on: Boolean) {
        if (auto) { if (on) dealSkip -= id else dealSkip += id } else { if (on) dealApply += id else dealApply -= id }
        changed()
    }

    private fun onScan(code: String, fromCamera: Boolean = false) {
        lifecycleScope.launch {
            try {
                val p = PosProduct.from(api.get("/pos/lookup", mapOf("code" to code, "customer_id" to customer?.id)) as JSONObject)
                if (p.batch?.expired == true) {
                    val msg = "Batch ${p.batch.batchNo} of ${p.name} has EXPIRED — do not sell it."
                    showMessage(msg); if (fromCamera) ScanBus.reply(false, msg)
                    return@launch
                }
                val unit = p.units.firstOrNull { it.id == p.scannedUnitId } ?: p.defaultUnit
                addLine(p, unit, p.batch)
                if (p.gs1BatchNo != null && p.batch == null) toast("Batch ${p.gs1BatchNo} isn't in this branch's stock — selling the first-expiring batch")
                if (fromCamera) ScanBus.reply(true, "Added ${p.name} (${unit.name}) · ${lines.size} on the bill")
            } catch (e: Exception) {
                if (handleAuth(e)) return@launch
                val msg = if (e is ApiException && e.status == 404) "Nothing found for “$code”." else e.message ?: "Lookup failed"
                showMessage(msg)
                if (fromCamera) ScanBus.reply(false, msg)
            }
        }
    }

    private fun renderResults() {
        resultsView.removeAllViews()
        resultsScroll.visibility = if (results.isEmpty() && dealResults.isEmpty()) View.GONE else View.VISIBLE
        for (d in dealResults) {
            val card = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                setBackgroundResource(R.drawable.card)
                setPadding(dp(14), dp(10), dp(14), dp(10))
                setOnClickListener { addDeal(d) }
            }
            card.addView(text("🎁 ${d.name}", 16f, R.color.success, bold = true))
            val adds = d.lines.joinToString(" + ") { (p, u, n) -> "$n ${p.units.firstOrNull { it.id == u }?.name.orEmpty()} ${p.name}" }
            card.addView(text(d.summary + if (adds.isNotEmpty()) "\nAdds $adds" else "", 13f, R.color.muted).apply { setPadding(0, dp(2), 0, 0) })
            resultsView.addView(card, lp().apply { setMargins(dp(12), dp(4), dp(12), dp(4)) })
        }
        for (p in results) {
            val card = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                setBackgroundResource(R.drawable.card)
                setPadding(dp(14), dp(10), dp(14), dp(10))
                alpha = if (p.sellable > 0) 1f else 0.6f
            }
            card.addView(text(p.name + if (p.isPrescription) "  Rx" else "", 16f, bold = true))
            val detail = listOfNotNull(p.generic, p.manufacturer, p.rack?.let { "Rack $it" }, if (p.sellable > 0) "In stock ${p.describe(p.sellable)}" else "Out of stock").joinToString(" · ")
            card.addView(text(detail, 13f, R.color.muted).apply { setPadding(0, dp(2), 0, dp(8)) })
            val packs = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
            p.saleUnits.forEach { u ->
                packs.addView(packButton("${u.name} ${u.price?.let { rs(it) } ?: "—"}", u.id == p.defaultUnit.id) {
                    addLine(p, u, null)
                    search.setText("")
                }, lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(40)).apply { marginEnd = dp(8) })
            }
            card.addView(HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(packs) })
            resultsView.addView(card, lp().apply { setMargins(dp(12), dp(4), dp(12), dp(4)) })
        }
    }

    private fun packButton(label: String, main: Boolean, onClick: () -> Unit) = TextView(this).apply {
        text = label
        textSize = 15f
        gravity = Gravity.CENTER
        setPadding(dp(14), 0, dp(14), 0)
        setTypeface(typeface, android.graphics.Typeface.BOLD)
        setBackgroundResource(R.drawable.pill)
        isSelected = main
        setTextColor(getColor(if (main) R.color.surface else R.color.text))
        setOnClickListener { onClick() }
    }

    // ── The bill ──

    private fun addLine(p: PosProduct, unit: PosUnit, batch: ScannedBatch?) {
        hideMessage()
        val existing = lines.indexOfFirst { it.unit.id == unit.id && it.batch?.id == batch?.id }
        if (existing >= 0) {
            lines[existing].quantity += 1
            // The newest line on top, like a receipt being written.
            lines.add(0, lines.removeAt(existing))
        } else {
            lines.add(0, CartLine(p, unit, 1, batch))
        }
        results = emptyList()
        renderResults()
        changed()
        cartScroll.post { cartScroll.smoothScrollTo(0, 0) }
    }

    private fun changed() {
        quote = null
        render()
        requote()
    }

    /** Prices from the server, a moment after the last change. */
    private fun requote() {
        quoteJob?.cancel()
        if (lines.isEmpty()) { quoteError = null; render(); return }
        quoteJob = lifecycleScope.launch {
            delay(300)
            try {
                val body = JSONObject().put("items", JSONArray(lines.map { it.toJson() }))
                customer?.let { body.put("customer_id", it.id) }
                billDiscount?.let { body.put("bill_discount", it.toJson()) }
                approvalId?.let { body.put("discount_request_id", it) }
                body.put("deals", dealsJson())
                val q = Quote.from(api.post("/sales/quote", body) as JSONObject)
                if (q.lines.size == lines.size) lines.forEachIndexed { i, l -> l.quote = q.lines[i] }
                quote = q
                quoteError = null
            } catch (e: Exception) {
                if (handleAuth(e)) return@launch
                quoteError = e.message
            }
            render()
        }
    }

    private fun render() {
        cartView.removeAllViews()
        emptyView.visibility = if (lines.isEmpty()) View.VISIBLE else View.GONE
        quote?.dealHints?.takeIf { it.isNotEmpty() }?.let { hints ->
            cartView.addView(text(hints.joinToString("\n") { "💡 $it" }, 14f, R.color.success).apply {
                setBackgroundColor(getColor(R.color.success_soft)); setPadding(dp(14), dp(10), dp(14), dp(10))
            }, lp().apply { setMargins(dp(12), dp(4), dp(12), dp(4)) })
        }
        lines.forEach { cartView.addView(lineView(it), lp().apply { setMargins(dp(12), dp(4), dp(12), dp(4)) }) }
        if (lines.isNotEmpty()) dealRow()?.let { cartView.addView(it, lp().apply { setMargins(dp(12), dp(8), dp(12), 0) }) }
        if (lines.isNotEmpty()) cartView.addView(billActions(), lp().apply { setMargins(dp(12), dp(8), dp(12), dp(8)) })
        emptyHeld()

        val total = quote?.total ?: lines.sumOf { it.estimate }
        totalView.text = rs(total)
        val count = lines.size
        val fig = quote?.figures
        countView.text = when {
            count == 0 -> "No items"
            quote == null -> "$count item${if (count == 1) "" else "s"} · pricing…"
            else -> "$count item${if (count == 1) "" else "s"}" + (fig!!.discount.takeIf { it > 0 }?.let { " · ${rs(it)} off" } ?: "")
        }
        val waiting = approvalStatus == "pending"
        val ask = quote?.needsApproval == true
        payButton.isEnabled = count > 0 && quote != null && quoteError == null && !paying
        payButton.text = when {
            count == 0 || quote == null -> "Pay"
            waiting -> "Waiting for manager…"
            ask -> "Ask manager"
            else -> "Pay ${rs(total)}"
        }
        if (quoteError != null) showMessage(quoteError) else if (messageView.tag == "quote") hideMessage()
        customerView.text = customer?.let { c -> "${c.name}  ·  ${c.code}" + (c.balance?.takeIf { it != 0L }?.let { "  ·  owes ${rs(it)}" } ?: "") }
            ?: "Walk-in customer · tap to choose an account"
        customerView.setTextColor(getColor(if (customer == null) R.color.muted else R.color.text))
    }

    private fun lineView(l: CartLine): View {
        val q = l.quote
        val row = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundResource(R.drawable.card)
            setPadding(dp(14), dp(10), dp(10), dp(10))
            setOnClickListener { editLine(l) }
        }
        val top = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.TOP }
        top.addView(text(l.product.name, 16f, bold = true), lp(0, weight = 1f))
        top.addView(text(rs(quote?.figures?.round(l.estimate) ?: l.estimate), 16f, bold = true, money = true).apply { setPadding(dp(8), 0, dp(4), 0) })
        row.addView(top)

        val detail = listOfNotNull(
            q?.let { "${rs(it.unitPrice)} / ${l.unit.name}" } ?: l.unit.price?.let { "${rs(it)} / ${l.unit.name}" },
            l.discountPercent.takeIf { it > 0 && l.product.isDiscountable }?.let { "-${trim(it)}%" },
            if (!l.product.isDiscountable) "no discount" else null,
            (l.batch?.batchNo ?: q?.batchNo)?.let { "Batch $it" + ((l.batch?.expiry ?: q?.expiry)?.let { e -> " · exp ${e.take(7)}" } ?: "") },
            l.product.rack?.let { "Rack $it" },
        ).joinToString(" · ")
        row.addView(text(detail, 13f, R.color.muted).apply { setPadding(0, dp(2), 0, 0) })
        if (q != null && q.dealDiscount > 0) row.addView(text("🎁 ${q.deals.joinToString(" + ")} · -${rs(q.dealDiscount)}", 13f, R.color.success).apply { setPadding(0, dp(2), 0, 0) })
        if (q != null && q.billDiscount > 0) row.addView(text("Bill discount -${rs(q.billDiscount)} · ${trim(q.effectivePercent)}% in all", 13f, R.color.muted).apply { setPadding(0, dp(2), 0, 0) })
        if (q?.needsApproval == true) row.addView(text("Discount ${trim(q.effectivePercent)}% is over the ${trim(quote?.discountLimit ?: 0.0)}% limit — a manager must approve", 13f, R.color.warning).apply { setPadding(0, dp(2), 0, 0) })
        q?.warnings?.forEach { w -> row.addView(text("⚠ $w", 13f, R.color.warning).apply { setPadding(0, dp(2), 0, 0) }) }

        // Pack · − qty +
        val controls = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL; setPadding(0, dp(8), 0, 0) }
        controls.addView(packButton(l.unit.name + if (l.product.saleUnits.size > 1) " ▾" else "", false) { choosePack(l) }, lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(40)))
        controls.addView(View(this), lp(0, 1, 1f))
        controls.addView(stepButton(R.drawable.ic_remove, "Less") {
            if (l.quantity > 1) { l.quantity -= 1; changed() } else removeLine(l)
        })
        controls.addView(text(l.quantity.toString(), 18f, bold = true, money = true).apply {
            gravity = Gravity.CENTER; minWidth = dp(44)
            setOnClickListener { askQuantity(l) }
        })
        controls.addView(stepButton(R.drawable.ic_add, "More") { l.quantity += 1; changed() })
        row.addView(controls)
        return row
    }

    private fun stepButton(icon: Int, description: String, onClick: () -> Unit) = ImageView(this).apply {
        setImageResource(icon)
        scaleType = ImageView.ScaleType.CENTER
        imageTintList = ColorStateList.valueOf(getColor(R.color.text))
        setBackgroundResource(R.drawable.btn_secondary)
        contentDescription = description
        setOnClickListener { onClick() }
        layoutParams = LinearLayout.LayoutParams(dp(44), dp(40))
    }

    private fun trim(d: Double) = if (d % 1.0 == 0.0) d.toLong().toString() else d.toString()

    private fun choosePack(l: CartLine) {
        val units = l.product.saleUnits
        if (units.size < 2) return
        val sheet = Sheet(this).title(l.product.name, "Sell it as")
        units.forEach { u ->
            sheet.body.addView(menuRow(R.drawable.ic_package, "${u.name}${if (u.multiplier > 1) " (${u.multiplier})" else ""}", u.price?.let { rs(it) }) {
                sheet.dismiss()
                if (u.id != l.unit.id) {
                    val same = lines.firstOrNull { it !== l && it.unit.id == u.id && it.batch?.id == l.batch?.id }
                    if (same != null) { same.quantity += l.quantity; lines.remove(l) } else l.unit = u
                    changed()
                }
            })
        }
        sheet.show()
    }

    private fun askQuantity(l: CartLine) {
        val sheet = Sheet(this, centered = true).title("Quantity", "${l.product.name} · ${l.unit.name}")
        val input = field("Quantity", InputType.TYPE_CLASS_NUMBER, 5).apply { setText(l.quantity.toString()); selectAll() }
        sheet.body.addView(input)
        sheet.buttonPair("Cancel", "Set") {
            val n = input.text.toString().toIntOrNull() ?: return@buttonPair
            if (n <= 0) removeLine(l) else { l.quantity = n; changed() }
        }
        sheet.show()
        input.requestFocus()
    }

    /** Tap a line: discount, quantity, remove. */
    private fun editLine(l: CartLine) {
        val q = l.quote
        val sheet = Sheet(this).title(l.product.name, listOfNotNull(l.product.generic, l.product.manufacturer).joinToString(" · ").ifEmpty { null })
        val info = listOfNotNull(
            "${l.quantity} ${l.unit.name}" + (q?.let { " × ${rs(it.unitPrice)} = ${rs(it.total)}" } ?: ""),
            q?.let { "Available: ${l.product.describe(it.available)}" },
            (l.batch?.batchNo ?: q?.batchNo)?.let { "Batch $it" + ((l.batch?.expiry ?: q?.expiry)?.let { e -> ", expires $e" } ?: "") + if (l.batch != null) " (scanned)" else " (first to expire)" },
            l.product.rack?.let { "Rack $it" },
        )
        sheet.message(info.joinToString("\n"))
        var discount: EditText? = null
        if (!l.product.isDiscountable) {
            sheet.body.addView(label("This product is never discounted"))
        } else if (session.can("sales:create")) {
            val limit = quote?.discountLimit
            sheet.body.addView(label("Discount % " + if (limit == null) "(no limit for you)" else "(up to ${trim(limit)}% — more goes to a manager)"))
            discount = field("0", InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_FLAG_DECIMAL, 5).apply { if (l.discountPercent > 0) setText(trim(l.discountPercent)) }
            sheet.body.addView(discount)
        }
        sheet.button("Done") {
            discount?.let { d ->
                val pct = d.text.toString().toDoubleOrNull() ?: 0.0
                if (pct != l.discountPercent) { l.discountPercent = pct.coerceIn(0.0, 100.0); changed() }
            }
            hideKeyboard()
        }
        sheet.button("Change quantity", ButtonKind.SECONDARY) { askQuantity(l) }
        sheet.button("Remove from bill", ButtonKind.DANGER_QUIET) { removeLine(l) }
        sheet.show()
    }

    private fun removeLine(l: CartLine) {
        lines.remove(l)
        changed()
    }

    private fun showMessage(text: String?) {
        messageView.text = text ?: "Something went wrong"
        messageView.visibility = View.VISIBLE
        messageView.tag = if (text == quoteError) "quote" else null
    }

    private fun hideMessage() { messageView.visibility = View.GONE }

    // ── Customer ──

    private fun chooseCustomer() {
        val sheet = Sheet(this).title("Customer", "Credit and corporate accounts. Leave as walk-in for cash sales.")
        val input = field("Name, code, phone or CNIC")
        sheet.body.addView(input)
        val list = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(0, dp(8), 0, 0) }
        sheet.body.addView(list)
        var job: Job? = null
        fun load(q: String) {
            job?.cancel()
            job = lifecycleScope.launch {
                delay(250)
                try {
                    val res = api.get("/customers", mapOf("search" to q, "status" to "active", "per_page" to 20)) as JSONObject
                    list.removeAllViews()
                    res.optJSONArray("data").objects().forEach { c ->
                        val ref = CustomerRef(c.getInt("id"), c.optString("code"), c.optString("name"), c.optLongOrNull("balance"), c.optBoolean("is_on_hold"))
                        val detail = listOfNotNull(ref.code, ref.balance?.takeIf { it != 0L }?.let { "owes ${rs(it)}" }, if (ref.onHold) "ON HOLD" else null).joinToString(" · ")
                        list.addView(menuRow(R.drawable.ic_person, ref.name, detail, color = if (ref.onHold) R.color.danger else R.color.text) {
                            sheet.dismiss(); hideKeyboard(); setCustomer(ref)
                        })
                    }
                    if (list.childCount == 0) list.addView(text("No accounts match.", 15f, R.color.muted).apply { setPadding(0, dp(8), 0, dp(8)) })
                } catch (e: Exception) {
                    if (!handleAuth(e)) { list.removeAllViews(); list.addView(text(e.message ?: "", 15f, R.color.danger)) }
                }
            }
        }
        input.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) = load(s.toString().trim())
        })
        load("")
        if (customer != null) sheet.button("Walk-in customer", ButtonKind.SECONDARY) { setCustomer(null) }
        sheet.show()
    }

    /** A customer can have their own price list: the bill is priced again. */
    private fun setCustomer(c: CustomerRef?) {
        customer = c
        changed()
    }

    // ── Pay ──

    private fun checkout() {
        val q = quote ?: return
        val methods = AppState.paymentMethods + if (customer != null) listOf("credit") else emptyList()
        var method = if (customer != null && "credit" in methods) "credit" else methods.firstOrNull() ?: "cash"
        val sheet = Sheet(this).title("Pay ${rs(q.total)}", customer?.let { "${it.name} · ${it.code}" } ?: "Walk-in customer")

        val chips = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        sheet.body.addView(label("Payment"))
        sheet.body.addView(HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(chips) })

        val cashBox = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        cashBox.addView(label("Cash received"))
        val received = field("${q.total / 100}", InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_FLAG_DECIMAL, 9)
        cashBox.addView(received)
        val quick = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; setPadding(0, dp(8), 0, 0) }
        val rupees = (q.total + 99) / 100
        listOf(rupees, ((rupees + 99) / 100) * 100, ((rupees + 499) / 500) * 500, ((rupees + 999) / 1000) * 1000).distinct().take(4).forEach { r ->
            quick.addView(packButton(String.format(java.util.Locale.US, "%,d", r), false) { received.setText(r.toString()) }, lp(0, dp(40), 1f).apply { marginEnd = dp(6) })
        }
        cashBox.addView(quick)
        val change = text("", 18f, R.color.success, bold = true, money = true).apply { setPadding(0, dp(10), 0, 0) }
        cashBox.addView(change)
        sheet.body.addView(cashBox)

        val reference = field("Reference (card slip, transaction id)")
        val referenceBox = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; addView(label("Reference (optional)")); addView(reference) }
        sheet.body.addView(referenceBox)

        sheet.body.addView(label("Patient (optional)"))
        val patient = field("Patient name", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_WORDS, 100)
        sheet.body.addView(patient)

        fun updateChange() {
            val got = toPaisa(received.text.toString())
            change.text = when {
                got == null || received.text.isBlank() -> ""
                got < q.total -> "Short by ${rs(q.total - got)}"
                else -> "Change ${rs(got - q.total)}"
            }
            change.setTextColor(getColor(if (got != null && got < q.total) R.color.danger else R.color.success))
        }
        received.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) = updateChange()
        })
        fun renderChips() {
            chips.removeAllViews()
            methods.forEach { m ->
                chips.addView(chip(methodLabel(m), m == method) { method = m; renderChips() })
            }
            cashBox.visibility = if (method == "cash") View.VISIBLE else View.GONE
            referenceBox.visibility = if (method == "cash" || method == "credit") View.GONE else View.VISIBLE
        }
        renderChips()

        sheet.button("Complete sale · ${rs(q.total)}") {
            hideKeyboard()
            val got = if (method == "cash") toPaisa(received.text.toString()) else null
            if (got != null && received.text.isNotBlank() && got < q.total) {
                showError("Not enough cash", "Received ${rs(got)} for a bill of ${rs(q.total)}.")
                return@button
            }
            submit(method, got, reference.text.toString().trim(), patient.text.toString().trim(), override = false)
        }
        sheet.button("Back to the bill", ButtonKind.SECONDARY)
        sheet.show()
    }

    private fun submit(method: String, received: Long?, reference: String, patient: String, override: Boolean) {
        val q = quote ?: return
        if (paying) return
        paying = true
        render()
        val (popup, _) = progressPopup("Saving the sale…")
        lifecycleScope.launch {
            try {
                val body = JSONObject()
                    .put("client_ref", clientRef)
                    .put("items", JSONArray(lines.map { it.toJson() }))
                    .put("payments", JSONArray().put(JSONObject().put("method", method).put("amount", q.total).apply { if (reference.isNotEmpty()) put("reference", reference) }))
                customer?.let { body.put("customer_id", it.id) }
                billDiscount?.let { body.put("bill_discount", it.toJson()) }
                approvalId?.let { body.put("discount_request_id", it) }
                body.put("deals", dealsJson())
                if (patient.isNotEmpty()) body.put("patient_name", patient)
                if (received != null) body.put("amount_received", received)
                if (override) body.put("credit_override", true)
                val sale = api.post("/sales", body) as JSONObject
                popup.dismiss()
                paying = false
                done(sale)
            } catch (e: Exception) {
                popup.dismiss()
                paying = false
                render()
                if (handleAuth(e)) return@launch
                val msg = e.message ?: "The sale was not saved"
                when {
                    // Nothing came back: the sale may or may not have gone through. Retrying with the same
                    // client_ref is safe — the server returns the sale it already made instead of selling twice.
                    e is ApiException && e.status == 0 -> Sheet(this@PosActivity, centered = true).title("No answer from the server")
                        .message("$msg\n\nTry again: if the sale was already saved, it won't be saved twice.").apply {
                            buttonPair("Back", "Try again") { submit(method, received, reference, patient, override) }
                        }.show()
                    e is ApiException && method == "credit" && !override && session.can("customers:credit-override") && e.status == 422 ->
                        Sheet(this@PosActivity, centered = true).title("Credit check").message("$msg\n\nYou may sell on account anyway; this is logged.").apply {
                            buttonPair("Back", "Sell anyway", ButtonKind.DANGER) { submit(method, received, reference, patient, override = true) }
                        }.show()
                    else -> {
                        showError("Sale not saved", msg)
                        requote() // stock or prices may have changed
                    }
                }
            }
        }
    }

    private fun done(sale: JSONObject) {
        val id = sale.getInt("id")
        val number = sale.optString("number")
        val total = sale.optLong("total")
        val change = sale.optLong("change")
        session.lastSaleId = id
        resetBill()

        val sheet = Sheet(this, centered = true).title("Sale saved", number)
        sheet.body.addView(text(rs(total), 30f, bold = true, money = true))
        if (change > 0) sheet.body.addView(text("Change ${rs(change)}", 20f, R.color.success, bold = true, money = true).apply { setPadding(0, dp(6), 0, 0) })
        val autoPrint = AppState.receiptSettings.autoPrint && Printers.current(this).kind != Printers.Kind.NONE
        sheet.button("New sale") { search.requestFocus() }
        sheet.button(if (autoPrint) "Print again" else "Print receipt", ButtonKind.SECONDARY, keepOpen = true) { printReceipt(id, reprint = autoPrint) }
        sheet.show()
        // The sheet stays up (with the change to give) while the receipt prints over it.
        if (autoPrint) printReceipt(id, reprint = false)
    }

    /** A fresh, empty bill. */
    private fun resetBill() {
        lines.clear()
        customer = null
        quote = null
        quoteError = null
        billDiscount = null
        dealApply.clear(); dealSkip.clear()
        approvalJob?.cancel()
        approvalId = null
        approvalStatus = null
        clientRef = UUID.randomUUID().toString()
        render()
    }

    // ── Bill discount & hold ──

    /** Deals on this bill (tap to remove) and deals it could have (tap to apply). */
    private fun dealRow(): View? {
        val q = quote ?: return null
        if (q.deals.isEmpty() && q.availableDeals.isEmpty()) return null
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        q.deals.forEach { d ->
            row.addView(packButton("🎁 ${d.name} -${rs(q.figures.round(d.discount))}  ✕", true) {
                confirm("Remove ${d.name}?", "This bill is charged without the deal.", "Remove") { setDeal(d.id, d.autoApply, false) }
            }, lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(40)).apply { marginEnd = dp(8) })
        }
        q.availableDeals.forEach { d ->
            row.addView(packButton("+ ${d.name} (${d.summary})", false) { setDeal(d.id, d.autoApply, true) },
                lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(40)).apply { marginEnd = dp(8) })
        }
        return HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(row) }
    }

    /** Under the lines: the bill discount and "hold". */
    private fun billActions(): View {
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        if (session.can("sales:create")) {
            row.addView(packButton(billDiscount?.let { "Bill discount ${it.label}" } ?: "Bill discount", billDiscount != null) { askBillDiscount() },
                lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(40)).apply { marginEnd = dp(8) })
        }
        row.addView(packButton("Hold bill", false) { holdBill() }, lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(40)))
        return HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(row) }
    }

    private fun askBillDiscount() {
        var type = billDiscount?.type ?: "percent"
        val sheet = Sheet(this, centered = true).title("Bill discount", "Spread over the items (not those marked “no discount”). Over your limit it goes to a manager.")
        val chips = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        val input = field("0", InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_FLAG_DECIMAL, 9).apply {
            billDiscount?.let { setText(if (it.type == "amount") trim(it.value / 100) else trim(it.value)); selectAll() }
        }
        fun renderChips() {
            chips.removeAllViews()
            listOf("percent" to "%", "amount" to "Rs").forEach { (t, l) -> chips.addView(chip(l, t == type) { type = t; renderChips() }) }
        }
        renderChips()
        sheet.body.addView(chips)
        sheet.body.addView(input)
        sheet.buttonPair("Remove", "Apply", onSecondary = { billDiscount = null; changed() }) {
            val v = input.text.toString().replace(",", "").toDoubleOrNull() ?: 0.0
            billDiscount = when {
                v <= 0 -> null
                type == "percent" -> BillDiscount("percent", v.coerceAtMost(100.0))
                else -> BillDiscount("amount", (toPaisa(input.text.toString()) ?: 0L).toDouble())
            }
            hideKeyboard()
            changed()
        }
        sheet.show()
        input.requestFocus()
    }

    /** The bill as the web till keeps it, so a bill held here can be opened there and back. */
    private fun heldPayload(): JSONObject = JSONObject()
        .put("ref", clientRef)
        .put("lines", JSONArray(lines.reversed().map { it.toHeld() }))
        .put("customerId", customer?.id ?: JSONObject.NULL)
        .put("customerName", customer?.name ?: JSONObject.NULL)
        .put("contactId", JSONObject.NULL)
        .put("patient", "").put("doctor", "")
        .put("approvalId", approvalId ?: JSONObject.NULL)
        .put("billDiscount", JSONObject().put("type", billDiscount?.type ?: "percent").put("value",
            billDiscount?.let { if (it.type == "amount") trim(it.value / 100) else trim(it.value) } ?: ""))
        .put("dealApply", JSONArray(dealApply.toList()))
        .put("dealSkip", JSONArray(dealSkip.toList()))

    private fun holdBill() {
        if (lines.isEmpty()) return
        val sheet = Sheet(this, centered = true).title("Put this bill on hold?", "${lines.size} item${if (lines.size == 1) "" else "s"} · ${rs(quote?.total ?: 0)}. Open it later from “Bills on hold” — on any till.")
        val name = field("Name or note (optional)", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_WORDS, 100).apply { customer?.let { setText(it.name) } }
        sheet.body.addView(name)
        sheet.buttonPair("Cancel", "Hold") {
            hideKeyboard()
            lifecycleScope.launch {
                try {
                    api.post("/held-bills", JSONObject()
                        .put("label", name.text.toString().trim().ifEmpty { JSONObject.NULL })
                        .put("payload", heldPayload())
                        .put("item_count", lines.size)
                        .put("total", quote?.total ?: 0))
                    approvalJob?.cancel()
                    resetBill()
                    toast("Bill on hold")
                    refreshHeldCount()
                } catch (e: Exception) {
                    if (!handleAuth(e)) fail("Could not hold the bill", e)
                }
            }
        }
        sheet.show()
    }

    private fun refreshHeldCount() {
        if (!session.can("sales:create")) return
        lifecycleScope.launch {
            try {
                heldCount = (api.get("/held-bills") as JSONArray).length()
                topSummary(if (heldCount > 0) "${session.userName} · $heldCount on hold" else session.userName)
                emptyHeld()
            } catch (_: Exception) {}
        }
    }

    /** On the empty bill: a reminder of bills on hold. */
    private fun emptyHeld() {
        val tag = "held"
        (emptyView as? LinearLayout)?.let { box ->
            box.findViewWithTag<View>(tag)?.let { box.removeView(it) }
            if (heldCount > 0) box.addView(packButton("$heldCount bill${if (heldCount == 1) "" else "s"} on hold — open", false) { showHeld() }.apply { this.tag = tag },
                lp(ViewGroup.LayoutParams.WRAP_CONTENT, dp(44)).apply { topMargin = dp(16) })
        }
    }

    private fun showHeld() {
        lifecycleScope.launch {
            try {
                val held = (api.get("/held-bills") as JSONArray).objects()
                heldCount = held.size
                val sheet = Sheet(this@PosActivity).title("Bills on hold", "Held on any till of this branch; cleared after 3 days.")
                if (held.isEmpty()) sheet.message("No bills on hold.")
                held.forEach { h ->
                    val n = h.optInt("item_count")
                    val title = "${h.optStringOrNull("label") ?: "No name"} · ${rs(h.optLong("total"))}\n$n item${if (n == 1) "" else "s"} · ${h.optString("held_by")} · ${Time.shortDayClock(h.optString("created_at"))}"
                    sheet.body.addView(menuRow(R.drawable.ic_receipt_long, title) {
                        sheet.dismiss(); resumeHeld(h)
                    })
                }
                sheet.show()
            } catch (e: Exception) {
                if (!handleAuth(e)) fail("Could not load bills on hold", e)
            }
        }
    }

    private fun resumeHeld(h: JSONObject) {
        fun open() = lifecycleScope.launch {
            try {
                val bill = api.delete("/held-bills/${h.getInt("id")}") as JSONObject
                val p = bill.optJSONObject("payload") ?: JSONObject()
                resetBill()
                clientRef = p.optStringOrNull("ref") ?: clientRef
                p.optJSONArray("lines").objects().mapNotNull { CartLine.fromHeld(it) }.reversed().forEach { lines.add(it) }
                p.optJSONObject("billDiscount")?.let { b ->
                    val v = b.optString("value").toDoubleOrNull() ?: 0.0
                    if (v > 0) billDiscount = BillDiscount(b.optString("type", "percent"), if (b.optString("type") == "amount") v * 100 else v)
                }
                p.optIntOrNull("approvalId")?.let { approvalId = it; pollApproval() }
                p.optJSONArray("dealApply")?.let { a -> (0 until a.length()).forEach { dealApply += a.optInt(it) } }
                p.optJSONArray("dealSkip")?.let { a -> (0 until a.length()).forEach { dealSkip += a.optInt(it) } }
                p.optIntOrNull("customerId")?.let { id ->
                    try {
                        val c = api.get("/customers/$id") as JSONObject
                        customer = CustomerRef(id, c.optString("code"), c.optString("name"), c.optJSONObject("ageing")?.optLongOrNull("balance"), c.optBoolean("is_on_hold"))
                    } catch (_: Exception) {}
                }
                changed()
                refreshHeldCount()
            } catch (e: Exception) {
                if (!handleAuth(e)) fail("Someone else already opened that bill", e)
                refreshHeldCount()
            }
        }
        if (lines.isEmpty()) { open(); return }
        confirm("Hold the current bill?", "The bill on screen goes on hold, then ${h.optStringOrNull("label") ?: "the held bill"} opens.", "Hold and open") {
            lifecycleScope.launch {
                try {
                    api.post("/held-bills", JSONObject().put("label", customer?.name ?: JSONObject.NULL).put("payload", heldPayload())
                        .put("item_count", lines.size).put("total", quote?.total ?: 0))
                    open()
                } catch (e: Exception) {
                    if (!handleAuth(e)) fail("Could not hold the bill", e)
                }
            }
        }
    }

    // ── Discount over the limit → a manager approves ──

    private fun askApproval() {
        val q = quote ?: return
        val sheet = Sheet(this, centered = true).title("Ask a manager?",
            "Discount ${rs(q.figures.discount)} on a ${rs(q.figures.items)} bill" + (q.discountLimit?.let { " (your limit: ${trim(it)}%)" } ?: "") +
                ". While you wait you can hold the bill and serve someone else.")
        val note = field("Note for the manager (optional)", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 255)
        sheet.body.addView(note)
        sheet.buttonPair("Cancel", "Send") {
            hideKeyboard()
            lifecycleScope.launch {
                try {
                    val body = JSONObject().put("client_ref", clientRef)
                        .put("items", JSONArray(lines.map { it.toJson() }))
                        .put("note", note.text.toString().trim().ifEmpty { JSONObject.NULL })
                    customer?.let { body.put("customer_id", it.id) }
                    billDiscount?.let { body.put("bill_discount", it.toJson()) }
                    body.put("deals", dealsJson())
                    val r = api.post("/discount-requests", body) as JSONObject
                    approvalId = r.getInt("id")
                    approvalStatus = r.optString("status")
                    render()
                    pollApproval()
                    toast("Sent — waiting for a manager")
                } catch (e: Exception) {
                    if (!handleAuth(e)) fail("Could not send the request", e)
                }
            }
        }
        sheet.show()
    }

    /** Checks every few seconds until the manager answers. */
    private fun pollApproval() {
        approvalJob?.cancel()
        val id = approvalId ?: return
        approvalJob = lifecycleScope.launch {
            while (approvalId == id) {
                try {
                    val r = api.get("/discount-requests/$id") as JSONObject
                    val status = r.optString("status")
                    val was = approvalStatus
                    approvalStatus = status
                    when (status) {
                        "approved" -> {
                            if (was == "pending") toast("Discount approved by ${r.optString("reviewed_by")}")
                            requote(); return@launch
                        }
                        "rejected" -> {
                            approvalId = null; approvalStatus = null
                            showError("Discount turned down", "${r.optStringOrNull("reviewed_by") ?: "The manager"} turned it down" +
                                (r.optStringOrNull("review_note")?.let { ": $it" } ?: "") + ". Change the discount to sell.")
                            render(); return@launch
                        }
                        "pending" -> render()
                        else -> { approvalId = null; approvalStatus = null; render(); return@launch }
                    }
                } catch (e: Exception) {
                    if (handleAuth(e)) return@launch
                }
                delay(3000)
            }
        }
    }

    private fun approvalWaiting() {
        Sheet(this, centered = true).title("Waiting for a manager", "They see the request on their screen. Hold the bill to serve the next customer meanwhile.").apply {
            button("Hold bill") { holdBill() }
            button("Cancel the request", ButtonKind.SECONDARY) {
                val id = approvalId ?: return@button
                lifecycleScope.launch {
                    try { api.post("/discount-requests/$id/cancel", JSONObject()) } catch (_: Exception) {}
                    approvalJob?.cancel(); approvalId = null; approvalStatus = null
                    requote()
                }
            }
            button("Keep waiting", ButtonKind.SECONDARY)
        }.show()
    }

    /** Managers: a nudge while a cashier waits for a discount approval. */
    private fun watchApprovals() {
        approverJob?.cancel()
        if (!session.can("sales:discount-override")) return
        approverJob = lifecycleScope.launch {
            while (true) {
                try {
                    val n = (api.get("/discount-requests", mapOf("status" to "pending")) as JSONArray).length()
                    if (n > waitingApprovals) {
                        Sheet(this@PosActivity, centered = true).title(if (n == 1) "A discount is waiting for you" else "$n discounts are waiting for you").apply {
                            buttonPair("Later", "Review") { startActivity(Intent(this@PosActivity, DiscountApprovalsActivity::class.java)) }
                        }.show()
                    }
                    waitingApprovals = n
                } catch (e: Exception) {
                    if (handleAuth(e)) return@launch
                }
                delay(20000)
            }
        }
    }
}
