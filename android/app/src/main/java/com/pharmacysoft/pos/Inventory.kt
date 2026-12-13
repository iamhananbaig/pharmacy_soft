package com.pharmacysoft.pos

import android.content.Context
import android.graphics.Typeface
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.Gravity
import android.view.View
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.TextView
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import java.util.Calendar
import java.util.Locale

// Purchasing and stock screens (Receive goods, Purchase orders, Opening stock, stock
// adjustments). Stock is counted in base units on the server; people see packs.

/** Same list as the server's Product::DOSAGE_FORMS. */
val DOSAGE_FORMS = listOf(
    "tablet", "capsule", "syrup", "suspension", "drops", "injection", "infusion", "cream",
    "ointment", "gel", "lotion", "inhaler", "spray", "sachet", "powder", "suppository",
    "solution", "device", "other",
)

data class Pack(val id: Int, val name: String, val multiplier: Int, val isPurchase: Boolean)

/** A product's packs, from any `units: [{ id, name, multiplier, is_purchase_unit? }]`. */
class Packs(units: List<JSONObject>) {
    val all: List<Pack> = units.map {
        Pack(it.optInt("id"), it.optString("name"), it.optInt("multiplier", 1).coerceAtLeast(1), it.optBoolean("is_purchase_unit"))
    }.sortedBy { it.multiplier }

    /** The pack suppliers sell in: marked as the purchase pack, else the biggest. */
    val purchase: Pack? get() = all.firstOrNull { it.isPurchase } ?: all.lastOrNull()

    fun byId(id: Int) = all.firstOrNull { it.id == id }

    /** 75 → "3 Box 1 Strip 5 Tablet"; 0 → "none". */
    fun describe(base: Long): String {
        if (base == 0L) return "none"
        if (all.isEmpty()) return base.toString()
        var left = kotlin.math.abs(base)
        val parts = mutableListOf<String>()
        for (u in all.sortedByDescending { it.multiplier }) {
            val n = left / u.multiplier
            if (n > 0) { parts += "$n ${u.name}"; left -= n * u.multiplier }
        }
        return (if (base < 0) "−" else "") + parts.joinToString(" ")
    }

    companion object {
        fun of(o: JSONObject?) = Packs(o?.optJSONArray("units").objects())
    }
}

/** What a status means to a person, and its colours. Status is never colour alone. */
data class Status(val label: String, val color: Int, val soft: Int)

fun statusOf(status: String): Status = when (status) {
    "draft" -> Status("Draft", R.color.warning, R.color.warning_soft)
    "sent" -> Status("Sent", R.color.primary, R.color.primary_soft)
    "partial" -> Status("Part received", R.color.primary, R.color.primary_soft)
    "received" -> Status("Received", R.color.success, R.color.success_soft)
    "posted" -> Status("Posted", R.color.success, R.color.success_soft)
    "closed" -> Status("Closed", R.color.muted, R.color.bg)
    "cancelled" -> Status("Cancelled", R.color.muted, R.color.bg)
    "reversed" -> Status("Reversed", R.color.danger, R.color.danger_soft)
    else -> Status(status.replaceFirstChar { it.uppercase() }, R.color.muted, R.color.bg)
}

object Dates {
    private val MONTHS = listOf("Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec")

    /** "2027-06-30" → "30-Jun-2027"; blank → null. */
    fun day(ymd: String?): String? {
        if (ymd.isNullOrBlank() || ymd.length < 10) return null
        val m = ymd.substring(5, 7).toIntOrNull() ?: return ymd
        return "${ymd.substring(8, 10)}-${MONTHS.getOrElse(m - 1) { "?" }}-${ymd.substring(0, 4)}"
    }

    /** Expiry for display: "Jun 2027". */
    fun expiry(ymd: String?): String? {
        if (ymd.isNullOrBlank() || ymd.length < 7) return null
        val m = ymd.substring(5, 7).toIntOrNull() ?: return ymd
        return "${MONTHS.getOrElse(m - 1) { "?" }} ${ymd.substring(0, 4)}"
    }

    /** Created / posted time: "08-Dec 01:35 PM". */
    fun stamp(iso: String?): String = iso?.let { Time.shortDayClock(it) }.orEmpty()

    /**
     * What people type on a pack → Y-m-d, or null if unreadable. "06/27", "6/2027" and
     * "2027-06" mean the end of that month (packs print month + year); "31/12/2027" and
     * "2027-12-31" are taken as they are.
     */
    fun parseExpiry(text: String): String? {
        val t = text.trim().replace('.', '/').replace('-', '/').replace(' ', '/')
        val p = t.split('/').filter { it.isNotEmpty() }.map { it.toIntOrNull() ?: return null }
        fun year(y: Int) = if (y < 100) 2000 + y else y
        fun endOfMonth(y: Int, m: Int): String? {
            if (m !in 1..12) return null
            val c = Calendar.getInstance().apply { clear(); set(year(y), m - 1, 1) }
            return String.format(Locale.US, "%04d-%02d-%02d", year(y), m, c.getActualMaximum(Calendar.DAY_OF_MONTH))
        }
        fun ymd(y: Int, m: Int, d: Int): String? {
            if (m !in 1..12 || d !in 1..31) return null
            return String.format(Locale.US, "%04d-%02d-%02d", year(y), m, d)
        }
        return when (p.size) {
            2 -> if (p[0] > 31) endOfMonth(p[0], p[1]) else endOfMonth(p[1], p[0])
            3 -> if (p[0] > 31) ymd(p[0], p[1], p[2]) else ymd(p[2], p[1], p[0])
            else -> null
        }
    }

    /** Y-m-d → what we show in an expiry field ("06/2027"). */
    fun expiryField(ymd: String?): String =
        if (ymd.isNullOrBlank() || ymd.length < 10) "" else "${ymd.substring(5, 7)}/${ymd.substring(0, 4)}"
}

/** Paisa → "120" / "12.50" for an input field (no "Rs."). */
fun rupeesField(paisa: Long?): String = paisa?.let {
    if (it % 100 == 0L) (it / 100).toString() else String.format(Locale.US, "%d.%02d", it / 100, it % 100)
}.orEmpty()

/**
 * A card row in a list: title (and a status pill) on top, details under it, an amount on
 * the right. Text wraps instead of squeezing the title.
 */
fun Context.listCard(
    title: String, lines: List<CharSequence>, amount: String? = null, status: Status? = null,
    problems: List<Pair<String, Boolean>> = emptyList(), onClick: (() -> Unit)?,
): LinearLayout = LinearLayout(this).apply {
    orientation = LinearLayout.VERTICAL
    setBackgroundResource(R.drawable.card)
    setPadding(dp(14), dp(12), dp(14), dp(12))
    val top = LinearLayout(context).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
    top.addView(text(title, 16f, bold = true), lp(0, weight = 1f))
    status?.let { top.addView(statusPill(it.label, it.color, it.soft), lp(android.view.ViewGroup.LayoutParams.WRAP_CONTENT).apply { marginStart = dp(8) }) }
    addView(top)
    val bottom = LinearLayout(context).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.BOTTOM }
    val details = LinearLayout(context).apply { orientation = LinearLayout.VERTICAL }
    lines.filter { it.isNotEmpty() }.forEach { details.addView(text(it, 14f, R.color.muted).apply { setPadding(0, dp(3), 0, 0) }) }
    bottom.addView(details, lp(0, weight = 1f))
    amount?.let { bottom.addView(text(it, 16f, bold = true, money = true).apply { setPadding(dp(8), 0, 0, 0) }) }
    addView(bottom)
    problems.forEach { (message, error) ->
        addView(text((if (error) "✕ " else "! ") + message, 13f, if (error) R.color.danger else R.color.warning).apply { setPadding(0, dp(4), 0, 0) })
    }
    if (onClick != null) {
        foreground = getDrawable(R.drawable.ripple_row)
        setOnClickListener { onClick() }
    }
    layoutParams = lp().apply { bottomMargin = dp(8) }
}

/** Label + value line inside a sheet ("Subtotal ........ Rs.1,200"). */
fun Context.keyValue(key: String, value: String, strong: Boolean = false) = LinearLayout(this).apply {
    orientation = LinearLayout.HORIZONTAL
    setPadding(0, dp(3), 0, dp(3))
    addView(text(key, 15f, if (strong) R.color.text else R.color.muted, bold = strong), lp(0, weight = 1f))
    addView(text(value, 15f, bold = strong, money = true))
}

/** Shared by the purchasing and stock screens: pickers, form fields, and calls with a spinner. */
abstract class InventoryActivity : BaseActivity() {

    protected fun looksLikeCode(s: String) = s.length >= 6 && (s.all { it.isDigit() } || s.startsWith("]") || s.contains('\u001d') || s.startsWith("(01)"))

    /** Runs [block] behind a spinner pop-up; errors are shown (or handled: signed out, blocked…). */
    protected fun working(message: String, failTitle: String = "Not saved", block: suspend () -> Unit) {
        val (popup, _) = progressPopup(message)
        lifecycleScope.launch {
            try {
                block()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                popup.dismiss()
                fail(failTitle, e)
            } finally {
                popup.dismiss()
            }
        }
    }

    /**
     * A sheet with a search box that lists matches as you type. [load] gets the text
     * (empty at first) and returns rows; [describe] gives each row's title and detail.
     */
    protected fun searchSheet(
        title: String, hint: String, load: suspend (String) -> List<JSONObject>,
        describe: (JSONObject) -> Pair<String, String?>, empty: String = "No matches", onPick: (JSONObject) -> Unit,
    ) {
        val sheet = Sheet(this).title(title)
        val box = field(hint, InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS)
        sheet.body.addView(box)
        val results = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(0, dp(8), 0, 0); minimumHeight = dp(240) }
        sheet.body.addView(results)
        var job: Job? = null
        fun search(q: String, wait: Boolean) {
            job?.cancel()
            job = lifecycleScope.launch {
                if (wait) delay(250)
                try {
                    val rows = load(q)
                    results.removeAllViews()
                    if (rows.isEmpty()) results.addView(text(empty, 15f, R.color.muted).apply { setPadding(dp(4), dp(12), 0, 0) })
                    rows.forEach { row ->
                        val (name, detail) = describe(row)
                        results.addView(LinearLayout(this@InventoryActivity).apply {
                            orientation = LinearLayout.VERTICAL
                            setBackgroundResource(R.drawable.ripple_row)
                            setPadding(dp(6), dp(10), dp(6), dp(10))
                            addView(text(name, 16f))
                            detail?.takeIf { it.isNotEmpty() }?.let { addView(text(it, 13f, R.color.muted)) }
                            setOnClickListener { hideKeyboard(); sheet.dismiss(); onPick(row) }
                        })
                    }
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    if (handleAuth(e)) { sheet.dismiss(); return@launch }
                    results.removeAllViews()
                    results.addView(text(e.message ?: "Search failed", 15f, R.color.danger))
                }
            }
        }
        box.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) = search(s.toString().trim(), wait = true)
        })
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.onDismiss { job?.cancel() }
        sheet.show()
        search("", wait = false)
    }

    protected fun pickSupplier(onPick: (JSONObject) -> Unit) = searchSheet(
        "Supplier", "Search suppliers",
        { q -> (api.get("/suppliers", mapOf("search" to q, "status" to "active", "goods" to 1, "per_page" to 30)) as JSONObject).optJSONArray("data").objects() },
        { it.optString("name") to listOfNotNull(it.optStringOrNull("contact_person"), it.optStringOrNull("phone")).joinToString(" · ") },
        "No supplier matches", onPick,
    )

    protected fun pickProduct(title: String = "Find a product", onPick: (JSONObject) -> Unit) = searchSheet(
        title, "Medicine name or code",
        { q -> if (q.length < 2) emptyList() else (api.get("/products", mapOf("search" to q, "status" to "active", "per_page" to 20)) as JSONObject).optJSONArray("data").objects() },
        { (it.optStringOrNull("display_name") ?: it.optString("name")) to listOfNotNull(it.optStringOrNull("code"), it.optJSONObject("manufacturer")?.optStringOrNull("name")).joinToString(" · ") },
        "Type at least 2 letters", onPick,
    )

    // ── Form pieces for sheets ──

    protected fun Sheet.section(title: String) { body.addView(label(title)) }

    protected fun Sheet.textInput(title: String, value: String?, hint: String = "", type: Int = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS, max: Int = 50): EditText {
        section(title)
        return field(hint, type, max).also { it.setText(value.orEmpty()); body.addView(it) }
    }

    protected fun Sheet.moneyInput(title: String, paisa: Long?, hint: String = "Rs.") =
        textInput(title, rupeesField(paisa), hint, InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_FLAG_DECIMAL, 12)

    /** Two fields side by side, each with its label. */
    protected fun Sheet.pair(first: Pair<String, EditText>, second: Pair<String, EditText>) {
        val row = LinearLayout(this@InventoryActivity).apply { orientation = LinearLayout.HORIZONTAL }
        listOf(first, second).forEachIndexed { i, (title, input) ->
            row.addView(LinearLayout(this@InventoryActivity).apply {
                orientation = LinearLayout.VERTICAL
                addView(label(title))
                addView(input)
            }, lp(0, weight = 1f).apply { if (i == 0) marginEnd = dp(6) else marginStart = dp(6) })
        }
        body.addView(row)
    }

    protected fun moneyField(paisa: Long?) = field("Rs.", InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_FLAG_DECIMAL, 12).apply { setText(rupeesField(paisa)) }

    /**
     * Phone keypads have no "/", so this takes digits and puts the slashes in as you type:
     * 1227 → 12/27, 122027 → 12/2027, 31122027 → 31/12/2027 (the server reads all of them).
     */
    protected fun expiryField(ymd: String?) = field("MM/YY", InputType.TYPE_CLASS_NUMBER, 10).apply {
        // Accept "/" (we insert it) but still show the number keypad.
        keyListener = android.text.method.DigitsKeyListener.getInstance("0123456789/")
        setRawInputType(InputType.TYPE_CLASS_NUMBER)
        setText(Dates.expiryField(ymd))
        addTextChangedListener(object : TextWatcher {
            private var busy = false
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) {
                if (busy || s == null) return
                val shaped = expirySlashes(s.toString())
                if (shaped == s.toString()) return
                busy = true
                s.replace(0, s.length, shaped)
                busy = false
            }
        })
    }

    /** Digits → MM/YY, MM/YYYY or DD/MM/YY(YY); never a trailing "/", so backspace works. */
    private fun expirySlashes(text: String): String {
        val d = text.filter(Char::isDigit).take(8)
        return when {
            d.length <= 2 -> d
            d.length <= 5 -> "${d.take(2)}/${d.drop(2)}"
            // 6 digits: 12/2027 when the last four look like a year, else 31/12/27
            d.length == 6 && d.drop(2).startsWith("20") -> "${d.take(2)}/${d.drop(2)}"
            else -> "${d.take(2)}/${d.substring(2, 4)}/${d.drop(4)}"
        }
    }

    /** − [ n ] + with a typed value; [read] gives the current number. */
    protected inner class Stepper(initial: Int, private val min: Int = 0) {
        val input: EditText = field("0", InputType.TYPE_CLASS_NUMBER, 7).apply {
            setText(initial.toString())
            gravity = Gravity.CENTER
            textSize = 20f
            setTypeface(Typeface.DEFAULT, Typeface.BOLD)
        }
        val view: LinearLayout = LinearLayout(this@InventoryActivity).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            addView(button("−", ButtonKind.SECONDARY) { set(read() - 1) }, lp(dp(56), dp(52)))
            addView(input, lp(0, dp(52), 1f).apply { marginStart = dp(8); marginEnd = dp(8) })
            addView(button("+", ButtonKind.SECONDARY) { set(read() + 1) }, lp(dp(56), dp(52)))
        }

        fun read(): Int = input.text.toString().trim().toIntOrNull() ?: 0
        fun set(n: Int) { input.setText(n.coerceAtLeast(min).toString()); input.setSelection(input.text.length) }
    }

    /** Pack chips; [onPick] fires on a change. Returns the chosen pack's getter. */
    protected fun Sheet.packChips(title: String, packs: Packs, selected: Pack?, onPick: (Pack) -> Unit = {}): () -> Pack? {
        var chosen = selected ?: packs.purchase
        if (packs.all.size <= 1) return { chosen }
        section(title)
        val row = LinearLayout(this@InventoryActivity).apply { orientation = LinearLayout.HORIZONTAL }
        fun render() {
            row.removeAllViews()
            packs.all.forEach { p ->
                row.addView(chip(if (p.multiplier > 1) "${p.name} ×${p.multiplier}" else p.name, p.id == chosen?.id) {
                    if (p.id != chosen?.id) { chosen = p; render(); onPick(p) }
                })
            }
        }
        render()
        body.addView(android.widget.HorizontalScrollView(this@InventoryActivity).apply { isHorizontalScrollBarEnabled = false; addView(row) })
        return { chosen }
    }

    // ── New product (an unknown barcode while receiving or counting) ──

    protected val canAddProduct get() = session.can("products:edit")

    /** An unknown barcode read by the camera: the form opens once the camera is closed. */
    private var pendingNew: Pair<String, () -> Unit>? = null

    /**
     * A scan matched no product. With products:edit the new-product form opens (after the
     * camera closes, for camera scans); [retry] then adds the saved product. Returns the
     * message to show.
     */
    protected fun unknownBarcode(barcode: String, fromCamera: Boolean, retry: () -> Unit): String {
        if (!canAddProduct) return "No product has barcode “$barcode”. Ask someone who can add products, or search by name."
        if (fromCamera) {
            pendingNew = barcode to retry
            return "“$barcode” is new — tap Done to add the product."
        }
        newProduct(barcode) { retry() }
        return "“$barcode” is new — add the product."
    }

    override fun onResume() {
        super.onResume()
        pendingNew?.let { (barcode, retry) -> pendingNew = null; newProduct(barcode) { retry() } }
    }

    /** Opens the add form ([barcode] = the unknown scan, if any). */
    protected fun newProduct(barcode: String?, onSaved: (JSONObject) -> Unit) = productForm(null, barcode, onSaved)

    /** Loads the product (with packs, barcodes and main prices) and opens it for editing. */
    protected fun editProduct(productId: Int, onSaved: (JSONObject) -> Unit) = working("Loading…", "Can't open the product") {
        productForm(api.get("/products/$productId") as JSONObject, null, onSaved)
    }

    /** One pack row in the product form. */
    private inner class PackRow(val id: Int?, name: String, multiplier: Int?, barcodes: String, price: Long?, val isBase: Boolean) {
        val name: EditText = field(if (isBase) "Tablet" else "e.g. Box", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_WORDS, 30).apply { setText(name) }
        val qty: EditText = field(if (isBase) "1" else "e.g. 30", InputType.TYPE_CLASS_NUMBER, 6).apply {
            setText(multiplier?.toString().orEmpty())
            if (isBase) { setText("1"); isEnabled = false }
        }
        val price: EditText = moneyField(price)
        val barcodes: EditText = field("Barcodes", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS, 300).apply { setText(barcodes) }
        lateinit var view: LinearLayout

        fun codes() = barcodes.text.toString().split(' ', ',', '\n').map { it.trim() }.filter { it.isNotEmpty() }
    }

    /**
     * Adds ([existing] null) or edits a product on the phone: name, strength, form, maker,
     * and its packs — each with its size in single units, barcodes and main-list price. On
     * a new product from an unknown scan, [barcode] goes on the biggest pack (chips move it).
     * Packs left out of an edit are retired by the server (history keeps them).
     */
    private fun productForm(existing: JSONObject?, barcode: String?, onSaved: (JSONObject) -> Unit) {
        val canPrice = session.can("prices:edit")
        val sheet = Sheet(this).title(if (existing == null) "New product" else "Edit product",
            existing?.optStringOrNull("code") ?: barcode?.let { "Barcode $it" })
        val name = sheet.textInput("Name", existing?.optString("name"), "e.g. Nexum", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_WORDS, 150)
        val strength = sheet.textInput("Strength", existing?.optStringOrNull("strength"), "e.g. 40mg")

        val units = existing?.optJSONArray("units").objects().filter { it.optBoolean("is_active", true) }.sortedBy { it.optInt("multiplier") }
        val rows = mutableListOf<PackRow>()
        if (units.isEmpty()) {
            rows += PackRow(null, "Tablet", 1, "", null, isBase = true)
            rows += PackRow(null, "Strip", null, "", null, isBase = false)
            rows += PackRow(null, "Box", null, barcode.orEmpty(), null, isBase = false)
        } else units.forEachIndexed { i, u ->
            rows += PackRow(u.optInt("id"), u.optString("name"), u.optInt("multiplier"),
                u.optJSONArray("barcodes").objects().joinToString(" ") { it.optString("barcode") }, u.optLongOrNull("price"), isBase = i == 0)
        }

        // Form chips; on a new product the base unit's name follows the form until typed over.
        var form = existing?.optStringOrNull("dosage_form") ?: "tablet"
        var baseTouched = existing != null
        sheet.section("Form")
        val forms = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        fun renderForms() {
            forms.removeAllViews()
            DOSAGE_FORMS.forEach { f ->
                forms.addView(chip(f.replaceFirstChar { it.uppercase() }, f == form) {
                    form = f
                    renderForms()
                    if (!baseTouched) rows[0].name.setText(baseUnitFor(f))
                })
            }
        }
        renderForms()
        sheet.body.addView(android.widget.HorizontalScrollView(this).apply {
            isHorizontalScrollBarEnabled = false; addView(forms)
            post { forms.getChildAt(DOSAGE_FORMS.indexOf(form).coerceAtLeast(0))?.let { scrollTo(it.left - dp(16), 0) } }
        })
        rows[0].name.setOnFocusChangeListener { _, has -> if (has) baseTouched = true }

        // Maker: picked from the list, or a new one typed there (created on save).
        var maker: JSONObject? = existing?.optJSONObject("manufacturer")
        sheet.section("Maker")
        val makerBox = text(maker?.optString("name") ?: "Tap to choose (optional)", 17f, if (maker == null) R.color.muted else R.color.text).apply {
            setBackgroundResource(R.drawable.field)
            setPadding(dp(14), dp(14), dp(14), dp(14))
            minHeight = dp(52)
            setOnClickListener {
                hideKeyboard()
                searchSheet(
                    "Maker", "Search or type a new maker",
                    { q ->
                        val found = (api.get("/manufacturers", mapOf("search" to q, "per_page" to 30)) as JSONObject).optJSONArray("data").objects()
                        if (q.length >= 2 && found.none { it.optString("name").equals(q, ignoreCase = true) }) listOf(JSONObject().put("id", 0).put("name", q)) + found else found
                    },
                    { if (it.optInt("id") == 0) "Add “${it.optString("name")}”" to "New maker" else it.optString("name") to null },
                    "No maker matches",
                ) { picked -> maker = picked; text = picked.optString("name"); setTextColor(getColor(R.color.text)) }
            }
        }
        sheet.body.addView(makerBox)

        // Packs
        sheet.section("Packs")
        sheet.body.addView(text("Stock is counted in the first (single) unit. Each pack says how many single units it holds." +
            (if (canPrice) " Prices are on the main list; fill one and the others are worked out." else ""), 13f, R.color.muted).apply { setPadding(0, 0, 0, dp(4)) })
        val packList = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        sheet.body.addView(packList)
        lateinit var renderPacks: () -> Unit
        fun card(row: PackRow): LinearLayout = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundResource(R.drawable.card)
            setPadding(dp(12), dp(4), dp(12), dp(12))
            fun pairRow(a: Pair<String, View>, b: Pair<String, View>) = addView(LinearLayout(context).apply {
                orientation = LinearLayout.HORIZONTAL
                listOf(a, b).forEachIndexed { i, (title, v) ->
                    (v.parent as? android.view.ViewGroup)?.removeView(v)
                    addView(LinearLayout(context).apply { orientation = LinearLayout.VERTICAL; addView(label(title)); addView(v) },
                        lp(0, weight = 1f).apply { if (i == 0) marginEnd = dp(6) else marginStart = dp(6) })
                }
            })
            pairRow((if (row.isBase) "Single unit" else "Pack name") to row.name, (if (row.isBase) "Units" else "Single units in it") to row.qty)
            if (canPrice) pairRow("Price (Rs.)" to row.price, "Barcodes" to row.barcodes)
            else { (row.barcodes.parent as? android.view.ViewGroup)?.removeView(row.barcodes); addView(label("Barcodes")); addView(row.barcodes) }
            if (!row.isBase) addView(text("Remove this pack", 14f, R.color.danger, bold = true).apply {
                setPadding(0, dp(10), 0, 0)
                setOnClickListener { rows.remove(row); renderPacks() }
            })
        }
        renderPacks = {
            packList.removeAllViews()
            rows.forEach { r -> r.view = card(r); packList.addView(r.view, lp().apply { bottomMargin = dp(8) }) }
        }
        renderPacks()
        sheet.body.addView(text("+ Add a pack", 15f, R.color.primary, bold = true).apply {
            setPadding(0, dp(4), 0, dp(4))
            setOnClickListener {
                if (rows.size >= 5) return@setOnClickListener toast("At most 5 packs.")
                rows += PackRow(null, "", null, "", null, isBase = false); renderPacks()
            }
        })

        // A new product from a scan: which pack the code is printed on (moves it between rows).
        if (barcode != null && existing == null) {
            sheet.section("Scanned barcode is on the")
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
            fun renderOn() {
                row.removeAllViews()
                rows.forEach { r ->
                    val label = r.name.text.toString().ifBlank { "Pack" }
                    row.addView(chip(label, barcode in r.codes()) {
                        rows.forEach { o -> o.barcodes.setText(o.codes().filter { it != barcode }.joinToString(" ")) }
                        r.barcodes.setText((r.codes() + barcode).joinToString(" "))
                        renderOn()
                    })
                }
            }
            renderOn()
            sheet.body.addView(android.widget.HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(row) })
        }
        val error = sheet.errorLine()

        sheet.button(if (existing == null) "Save product" else "Save changes", keepOpen = true) {
            val n = name.text.toString().trim()
            // Rows with no size are skipped on a new product (e.g. no strip), refused on an edit.
            val filled = rows.filter { it.isBase || it.qty.text.isNotBlank() || it.id != null }
            val sizes = filled.map { it.qty.text.toString().trim().toIntOrNull() }
            val priceResults = filled.map { it.price.paisa() }
            when {
                n.length < 2 -> return@button error.showError("Enter the product's name.")
                filled.any { it.name.text.isBlank() } -> return@button error.showError("Every pack needs a name, e.g. Tablet, Strip, Box.")
                sizes.drop(1).any { it == null || it < 2 } -> return@button error.showError("Each pack must hold 2 or more single units.")
                sizes.toSet().size != sizes.size -> return@button error.showError("Two packs have the same size.")
                filled.map { it.name.text.toString().trim().lowercase() }.toSet().size != filled.size -> return@button error.showError("Two packs have the same name.")
                canPrice && priceResults.any { it.isFailure } -> return@button error.showError("Prices must be amounts, e.g. 120 or 85.50.")
                filled.flatMap { it.codes() }.let { it.toSet().size != it.size } -> return@button error.showError("The same barcode is on two packs.")
                barcode != null && existing == null && filled.none { barcode in it.codes() } -> return@button error.showError("The scanned barcode isn't on any pack — pick the pack it's printed on.")
            }
            hideKeyboard()
            val biggest = filled.maxBy { it.qty.text.toString().toIntOrNull() ?: 1 }
            val purchaseId = units.firstOrNull { it.optBoolean("is_purchase_unit") }?.optInt("id")
            val unitsBody = JSONArray()
            filled.forEach { r ->
                unitsBody.put(JSONObject().apply {
                    r.id?.let { put("id", it) }
                    put("name", r.name.text.toString().trim())
                    put("multiplier", r.qty.text.toString().trim().toIntOrNull() ?: 1)
                    // Keep the existing purchase pack; a new product buys in its biggest pack.
                    put("is_purchase_unit", if (purchaseId != null && filled.any { it.id == purchaseId }) r.id == purchaseId else r === biggest)
                    put("barcodes", JSONArray(r.codes()))
                })
            }
            sheet.dismiss()
            working(if (existing == null) "Saving product…" else "Saving changes…") {
                var makerId: Any = JSONObject.NULL
                maker?.let { m ->
                    makerId = if (m.optInt("id") > 0) m.optInt("id")
                    else (api.post("/manufacturers", JSONObject().put("name", m.optString("name"))) as JSONObject).getInt("id")
                }
                val body = JSONObject().put("name", n).put("strength", strength.text.toString().trim().ifEmpty { JSONObject.NULL })
                    .put("dosage_form", form).put("manufacturer_id", makerId).put("units", unitsBody)
                val product = (if (existing == null) api.post("/products", body) else api.put("/products/${existing.getInt("id")}", body)) as JSONObject
                // Main-list prices that changed, matched to the saved packs by size.
                if (canPrice) {
                    val saved = product.optJSONArray("units").objects().filter { it.optBoolean("is_active", true) }
                    val items = JSONArray()
                    filled.forEachIndexed { i, r ->
                        val price = priceResults[i].getOrNull()
                        val unit = saved.firstOrNull { it.optInt("multiplier") == (sizes[i] ?: 1) } ?: return@forEachIndexed
                        if (price != unit.optLongOrNull("price")) items.put(JSONObject().put("product_unit_id", unit.getInt("id")).put("price", price ?: JSONObject.NULL))
                    }
                    if (items.length() > 0) {
                        val lists = api.get("/price-lists") as JSONArray
                        val main = (0 until lists.length()).map { lists.getJSONObject(it) }.firstOrNull { it.optBoolean("is_main") }
                        if (main != null) api.put("/price-lists/${main.getInt("id")}/items", JSONObject().put("items", items))
                    }
                }
                toast(if (existing == null) "Added ${product.optString("name")}" else "Saved ${product.optString("name")}")
                onSaved(product)
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    private fun baseUnitFor(form: String) = when (form) {
        "tablet" -> "Tablet"; "capsule" -> "Capsule"; "sachet" -> "Sachet"; "suppository" -> "Suppository"; "inhaler" -> "Inhaler"
        "injection" -> "Vial"; "cream", "ointment", "gel" -> "Tube"; "powder" -> "Pack"; "device", "other" -> "Piece"
        else -> "Bottle"
    }

    /** A red line in a sheet that shows a validation message. */
    protected fun Sheet.errorLine(): TextView = text("", 14f, R.color.danger).also {
        it.visibility = View.GONE
        it.setPadding(0, dp(10), 0, 0)
        body.addView(it)
    }

    protected fun TextView.showError(message: String) { text = message; visibility = View.VISIBLE }

    /** Money typed in rupees → paisa; blank → null; [bad] when it isn't a number. */
    protected fun EditText.paisa(): Result<Long?> {
        val t = text.toString().trim()
        if (t.isEmpty()) return Result.success(null)
        return toPaisa(t)?.takeIf { it >= 0 }?.let { Result.success(it) } ?: Result.failure(IllegalArgumentException())
    }
}
