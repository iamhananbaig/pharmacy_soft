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
import org.json.JSONObject
import java.util.Calendar
import java.util.Locale

// Purchasing and stock screens (Receive goods, Purchase orders, Opening stock, stock
// adjustments). Stock is counted in base units on the server; people see packs.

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
        { q -> (api.get("/suppliers", mapOf("search" to q, "status" to "active", "per_page" to 30)) as JSONObject).optJSONArray("data").objects() },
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

    protected fun expiryField(ymd: String?) = field("MM/YYYY", InputType.TYPE_CLASS_DATETIME, 10).apply { setText(Dates.expiryField(ymd)) }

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
