package com.pharmacysoft.pos

import android.app.DatePickerDialog
import android.content.Intent
import android.os.Bundle
import android.view.Gravity
import android.view.View
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import org.json.JSONObject
import java.util.Calendar
import java.util.Date
import java.util.Locale
import kotlin.math.abs
import kotlin.math.roundToInt

/**
 * Report screens: a row of branch chips (this branch, another one, or all together) over a
 * page of cards. Branch choice needs `reports:view`; the server decides which branches a user
 * may see (GET /reports/branches).
 */
abstract class ReportScreenActivity : ListScreenActivity() {
    private data class Choice(val key: String, val label: String)

    private var options: List<Choice> = emptyList()
    private var picked = ""
    private var loadJob: Job? = null

    /** `branches` query value: null = the active branch. */
    protected val branchesParam: String? get() = picked.takeIf { it.isNotEmpty() }
    protected val severalBranches: Boolean get() = picked == "all"
    protected val scopeLabel: String
        get() = options.firstOrNull { it.key == picked }?.takeIf { picked.isNotEmpty() }?.let { if (it.key == "all") "All branches" else it.label }
            ?: session.branch?.let { "${it.name} (${it.code})" }.orEmpty()

    protected fun setUpReport(title: String) {
        setUpList(title, null)
        if (session.can("reports:view")) loadBranches()
    }

    /** Last in the top bar: Refresh, then the ☰ menu. */
    protected fun addCommonActions() {
        addTopAction(R.drawable.ic_refresh, "Refresh") { reload() }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
    }

    private fun loadBranches(): Job = lifecycleScope.launch {
        try {
            val res = api.get("/reports/branches") as JSONObject
            val active = res.optInt("active_id")
            val list = res.optJSONArray("branches").objects()
            if (list.size < 2) return@launch
            options = list.map { Choice(if (it.optInt("id") == active) "" else it.optInt("id").toString(), it.optString("code")) } + Choice("all", "All")
            renderBranchChips()
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            // No choice offered; the active branch still works.
        }
    }

    private fun renderBranchChips(): Unit = renderChips(options.map { it.key to it.label }, picked) { key ->
        picked = key
        renderBranchChips()
        topSummary(scopeLabel)
        reload()
    }

    /** Loads [path] and draws it with [draw]; keeps the old page while refreshing. */
    protected fun loadPage(path: String, query: Map<String, Any?>, draw: (JSONObject) -> Unit) {
        loadJob?.cancel()
        if (content.childCount == 0) state.loading("Loading…") else busy(true)
        loadJob = lifecycleScope.launch {
            try {
                val res = api.get(path, query + ("branches" to branchesParam)) as JSONObject
                content.removeAllViews()
                state.hide()
                draw(res)
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                if (!handleAuth(e)) {
                    if (content.childCount == 0) state.error(e) { reload() } else fail("Couldn't refresh", e)
                }
            } finally {
                busy(false)
            }
        }
    }

    // ── Page pieces ──

    /** A white card with a heading, for key / value rows. */
    protected fun card(title: String?, action: Pair<String, () -> Unit>? = null): LinearLayout {
        val c = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundResource(R.drawable.card)
            setPadding(dp(14), dp(12), dp(14), dp(12))
        }
        if (title != null) {
            val head = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
            head.addView(text(title, 16f, bold = true), lp(0, weight = 1f))
            action?.let { (label, go) ->
                head.addView(text(label, 14f, R.color.primary, bold = true).apply {
                    setPadding(dp(8), dp(4), 0, dp(4)); foreground = getDrawable(R.drawable.ripple_row); setOnClickListener { go() }
                })
            }
            c.addView(head, lp().apply { bottomMargin = dp(4) })
        }
        content.addView(c, lp().apply { bottomMargin = dp(10) })
        return c
    }

    /** Two big figures side by side. */
    protected fun tiles(vararg items: Triple<String, String, Pair<String, Int>?>) {
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        items.forEachIndexed { i, (title, value, sub) ->
            val t = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                setBackgroundResource(R.drawable.card)
                setPadding(dp(14), dp(12), dp(14), dp(12))
            }
            t.addView(text(title, 13f, R.color.muted))
            t.addView(text(value, 21f, bold = true, money = true).apply { setPadding(0, dp(2), 0, 0) })
            sub?.let { (s, color) -> t.addView(text(s, 13f, color).apply { setPadding(0, dp(2), 0, 0) }) }
            row.addView(t, lp(0, weight = 1f).apply { if (i > 0) marginStart = dp(10) })
        }
        content.addView(row, lp().apply { bottomMargin = dp(10) })
    }

    protected fun LinearLayout.row(key: String, value: String, strong: Boolean = false, muted: Boolean = false) =
        addView(keyValue(key, value, strong).apply { if (muted) (getChildAt(1) as TextView).setTextColor(getColor(R.color.muted)) })

    protected fun LinearLayout.note(value: String, color: Int = R.color.muted) = addView(text(value, 14f, color).apply { setPadding(0, dp(3), 0, dp(3)) })

    protected fun signed(paisa: Long) = when {
        paisa == 0L -> "Balanced"
        paisa < 0 -> "Short ${rs(-paisa)}"
        else -> "Over ${rs(paisa)}"
    }

    protected fun plural(n: Int, one: String, many: String = one + "s") = "$n ${if (n == 1) one else many}"
}

/** The owner's view on the phone: today, this month, takings, what's owed and stock value. */
class DashboardActivity : ReportScreenActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setUpReport("Dashboard")
        addCommonActions()
        findViewById<View>(R.id.listFooter).visibility = View.VISIBLE
        findViewById<TextView>(R.id.listFooterNote).text = "Sales, cash and drawers for one day"
        findViewById<Button>(R.id.listFooterButton).apply {
            text = "Day end"
            setOnClickListener { startActivity(Intent(this@DashboardActivity, DayEndActivity::class.java)) }
        }
    }

    override fun onResume() {
        super.onResume()
        if (ready) reload()
    }

    override fun reload() = loadPage("/dashboard", emptyMap()) { d -> draw(d) }

    private fun change(now: Long, before: Long): Pair<String, Int>? {
        if (before <= 0) return null
        val pct = ((now - before) * 100.0 / before).roundToInt()
        return (if (pct >= 0) "▲ $pct%" else "▼ ${abs(pct)}%") to (if (pct >= 0) R.color.success else R.color.danger)
    }

    private fun draw(d: JSONObject) {
        val today = d.optJSONObject("today") ?: JSONObject()
        val yesterday = d.optJSONObject("yesterday") ?: JSONObject()
        val month = d.optJSONObject("month") ?: JSONObject()
        val lastMonth = d.optJSONObject("last_month_to_date") ?: JSONObject()
        val withProfit = !today.isNull("profit")

        tiles(
            Triple("Today", rs(today.optLong("net")), change(today.optLong("net"), yesterday.optLong("net"))?.let { (t, c) -> "$t vs yesterday" to c }
                ?: (plural(today.optInt("bills"), "bill") to R.color.muted)),
            Triple("This month", rs(month.optLong("net")), change(month.optLong("net"), lastMonth.optLong("net"))?.let { (t, c) -> "$t vs last month" to c }
                ?: (plural(month.optInt("bills"), "bill") to R.color.muted)),
        )
        card("Today").apply {
            if (today.optLong("discount") > 0) row("Discounts", rs(today.optLong("discount")))
            if (today.optLong("returns") > 0) row("Returns", "− ${rs(today.optLong("returns"))}")
            if (withProfit) row("Profit", rs(today.optLong("profit")) + (today.optDoubleOrNull("margin")?.let { " · ${fmt1(it)}%" } ?: ""), strong = true)
            row("Yesterday", rs(yesterday.optLong("net")), muted = true)
        }
        if (withProfit) card("This month").apply {
            row("Profit", rs(month.optLong("profit")) + (month.optDoubleOrNull("margin")?.let { " · ${fmt1(it)}%" } ?: ""), strong = true)
            row("Last month to this day", rs(lastMonth.optLong("net")), muted = true)
        }

        // The server lists only days with sales: fill in the quiet ones.
        val byDay = d.optJSONArray("daily").objects().associate { it.optString("key") to it.optLong("net") }
        val cal = Calendar.getInstance(Time.KARACHI).apply { add(Calendar.DAY_OF_MONTH, -29) }
        val days = (0 until 30).map { Time.ymd(cal.time).also { cal.add(Calendar.DAY_OF_MONTH, 1) } }.map { it to (byDay[it] ?: 0L) }
        if (byDay.isNotEmpty()) card("Last 30 days").addView(bars(days))

        val branches = d.optJSONArray("branches").objects()
        if (branches.isNotEmpty()) card("By branch").apply {
            branches.forEach { b ->
                val m = b.optJSONObject("month") ?: JSONObject()
                addView(keyValue("${b.optString("code")}  ${b.optString("name")}", rs(b.optLong("today"))))
                note("Month ${rs(m.optLong("net"))}" + (if (!m.isNull("profit")) " · profit ${rs(m.optLong("profit"))}" else ""))
            }
        }

        val payments = d.optJSONArray("payments_today").objects()
        if (payments.isNotEmpty()) card("Takings today").apply {
            payments.forEach { p -> row(p.optString("label"), rs(p.optLong("net"))) }
        }

        val top = d.optJSONArray("top_products").objects()
        if (top.isNotEmpty()) card("Best sellers this month").apply {
            top.take(5).forEachIndexed { i, p -> row("${i + 1}. ${p.optString("label")}", rs(p.optLong("net"))) }
        }

        val receivables = d.optJSONObject("receivables")
        val payables = d.optLongOrNull("payables")
        if (receivables != null || payables != null) card("Money owed").apply {
            receivables?.let {
                row("Customers owe us (${it.optInt("customers")})", rs(it.optLong("balance")))
                if (it.optLong("overdue") > 0) row("of which overdue", rs(it.optLong("overdue")), muted = true)
            }
            payables?.let { row("We owe suppliers", rs(it)) }
        }

        d.optJSONObject("stock")?.let { s ->
            card("Stock at cost").apply {
                row("Value", rs(s.optLong("value")), strong = true)
                if (s.optLong("expired") > 0) row("Expired, still on shelves", rs(s.optLong("expired")))
                if (s.optLong("written_off_month") > 0) row("Written off this month", rs(s.optLong("written_off_month")), muted = true)
            }
        }

        val voids = d.optInt("pending_voids")
        if (voids > 0) {
            content.addView(listCard("${plural(voids, "void request")} waiting", listOf("Bills cashiers asked to cancel"),
                status = Status("Waiting", R.color.warning, R.color.warning_soft),
                onClick = if (session.can("sales:void-approve")) ({ startActivity(Intent(this, VoidsActivity::class.java)) }) else null))
        }
    }

    /** Net sales per day as bars; the best day is darkest. */
    private fun bars(days: List<Pair<String, Long>>): View {
        val max = days.maxOf { it.second }.coerceAtLeast(1)
        val box = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        val chart = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.BOTTOM }
        val height = dp(90)
        days.forEach { (day, total) ->
            val net = total.coerceAtLeast(0)
            val bar = View(this).apply {
                setBackgroundColor(getColor(if (net == max) R.color.primary else R.color.chart_bar))
                contentDescription = "${Dates.day(day)}: ${rs(total)}"
                setOnClickListener { toast("${Dates.day(day)} · ${rs(total)}") }
            }
            chart.addView(bar, LinearLayout.LayoutParams(0, (height * net / max).toInt().coerceAtLeast(dp(2)), 1f).apply { marginEnd = dp(2) })
        }
        box.addView(chart, lp(height = height))
        val axis = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        axis.addView(text(Dates.day(days.first().first).orEmpty(), 12f, R.color.muted), lp(0, weight = 1f))
        axis.addView(text("Best ${rs(max)}", 12f, R.color.muted))
        box.addView(axis, lp().apply { topMargin = dp(4) })
        return box
    }
}

/**
 * Day end on the phone: sales, takings by method, each drawer counted or not, purchasing,
 * stock losses and what is still open. Share it (WhatsApp…) or print it.
 */
class DayEndActivity : ReportScreenActivity() {
    private var date = Time.ymd(Date())
    private var last: JSONObject? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setUpReport("Day end")
        addTopAction(R.drawable.ic_share, "Share") { last?.let { share(it) } }
        addTopAction(R.drawable.ic_print, "Print") { last?.let { print(it) } }
        addCommonActions()
    }

    override fun onResume() {
        super.onResume()
        if (ready) reload()
    }

    override fun reload() = loadPage("/reports/day-end", mapOf("date" to date)) { d ->
        last = d
        draw(d)
    }

    private fun shift(days: Int) {
        val c = Calendar.getInstance(Time.KARACHI).apply { time = Time.parse(date + "T12:00:00+05:00") ?: Date(); add(Calendar.DAY_OF_MONTH, days) }
        val next = Time.ymd(c.time)
        if (next <= Time.ymd(Date())) { date = next; reload() }
    }

    private fun pickDate() {
        val c = Calendar.getInstance(Time.KARACHI).apply { time = Time.parse(date + "T12:00:00+05:00") ?: Date() }
        DatePickerDialog(this, { _, y, m, d ->
            date = String.format(Locale.US, "%04d-%02d-%02d", y, m + 1, d)
            reload()
        }, c.get(Calendar.YEAR), c.get(Calendar.MONTH), c.get(Calendar.DAY_OF_MONTH)).apply { datePicker.maxDate = System.currentTimeMillis() }.show()
    }

    private fun dateBar(isToday: Boolean) {
        val bar = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        fun arrow(icon: Int, desc: String, enabled: Boolean, go: () -> Unit) = topAction(icon, desc, go).apply {
            isEnabled = enabled; alpha = if (enabled) 1f else 0.3f
        }
        bar.addView(arrow(R.drawable.ic_chevron_left, "Previous day", true) { shift(-1) })
        bar.addView(text((if (isToday) "Today · " else "") + (Time.parse(date + "T12:00:00+05:00")?.let { Time.dayLong(it) } ?: date), 17f, bold = true).apply {
            gravity = Gravity.CENTER
            minHeight = dp(44)
            foreground = getDrawable(R.drawable.ripple_row)
            setOnClickListener { pickDate() }
        }, lp(0, weight = 1f))
        bar.addView(arrow(R.drawable.ic_chevron_right, "Next day", !isToday) { shift(1) })
        content.addView(bar, lp().apply { bottomMargin = dp(6) })
    }

    private fun draw(d: JSONObject) {
        val s = d.optJSONObject("sales") ?: JSONObject()
        val cash = d.optJSONObject("cash") ?: JSONObject()
        val purchases = d.optJSONObject("purchases")
        val several = d.optJSONArray("branches").objects().size > 1
        dateBar(d.optBoolean("is_today"))

        // What still needs doing before the day is over.
        val open = cash.optInt("drawers") - cash.optInt("closed")
        val todo = listOfNotNull(
            if (open > 0) "${plural(open, "drawer")} not counted (${rs(cash.optLong("not_counted"))} cash)" else null,
            d.optInt("pending_voids").takeIf { it > 0 }?.let { "${plural(it, "void request")} waiting" },
            purchases?.optInt("drafts")?.takeIf { it > 0 }?.let { "${plural(it, "goods receipt")} not posted" },
        )
        if (todo.isNotEmpty()) {
            content.addView(listCard("Still open", todo, status = Status("To do", R.color.warning, R.color.warning_soft), onClick = null))
        }

        val profit = s.optLongOrNull("profit")
        tiles(
            Triple("Net sales", rs(s.optLong("net")), plural(s.optInt("bills"), "bill") to R.color.muted),
            if (profit != null) Triple("Profit", rs(profit), (s.optDoubleOrNull("margin")?.let { "${fmt1(it)}% margin" } ?: "—") to R.color.muted)
            else Triple("Returns", rs(s.optLong("returns")), plural(s.optInt("returns_count"), "return") to R.color.muted),
        )
        val counted = d.optJSONArray("drawers").objects().any { it.optInt("shifts") > 0 }
        tiles(
            Triple("Cash expected", rs(cash.optLong("expected")), "${cash.optInt("closed")} of ${plural(cash.optInt("drawers"), "drawer")} counted" to R.color.muted),
            Triple("Cash difference", if (counted) signed(cash.optLong("variance")) else "—",
                if (counted) "counted ${rs(cash.optLong("counted") - cash.optLong("floats"))}" to (if (cash.optLong("variance") < 0) R.color.danger else R.color.muted)
                else "nothing counted yet" to R.color.muted),
        )

        card("Sales").apply {
            row("Gross", rs(s.optLong("gross")))
            if (s.optLong("discount") > 0) row("Discounts", "− ${rs(s.optLong("discount"))}")
            if (s.optLong("returns") > 0) row("Returns (${s.optInt("returns_count")})", "− ${rs(s.optLong("returns"))}")
            row("Net sales", rs(s.optLong("net")), strong = true)
            // Bills are rounded to the rupee: this is why takings differ from net sales.
            if (s.optLong("rounding") != 0L) row("Rounded on bills", rs(s.optLong("rounding")), muted = true)
            if (s.optLong("credit") > 0) row("Sold on account", rs(s.optLong("credit")), muted = true)
            if (s.optInt("voided_bills") > 0) row("Voided (${s.optInt("voided_bills")}), not counted", rs(s.optLong("voided_amount")), muted = true)
            s.optLongOrNull("cost")?.let { row("Cost of goods sold", rs(it), muted = true) }
        }

        val payments = d.optJSONArray("payments").objects()
        val receipts = d.optJSONArray("receipts").objects()
        card("Takings").apply {
            if (payments.isEmpty()) note("Nothing taken.")
            payments.forEach { p ->
                row("${p.optString("label")} (${p.optInt("bills")})", rs(p.optLong("net")))
                if (p.optLong("refunds") > 0) note("after ${rs(p.optLong("refunds"))} paid back")
            }
            if (receipts.isNotEmpty()) addView(label("Received on accounts"))
            receipts.forEach { p -> row("${p.optString("label")} (${p.optInt("count")})", rs(p.optLong("amount"))) }
        }

        val drawers = d.optJSONArray("drawers").objects()
        val canCount = session.can("cash:close")
        card("Drawers").apply {
            if (drawers.isEmpty()) note("No drawer used.")
            drawers.forEach { w ->
                val name = (if (several) "${w.optString("branch_code")}  " else "") + w.optString("name")
                val closed = w.optBoolean("closed")
                val shifts = w.optInt("shifts")
                val v = w.optLong("variance")
                addView(LinearLayout(this@DayEndActivity).apply {
                    orientation = LinearLayout.HORIZONTAL
                    gravity = Gravity.CENTER_VERTICAL
                    setPadding(0, dp(4), 0, dp(4))
                    val left = LinearLayout(context).apply { orientation = LinearLayout.VERTICAL }
                    left.addView(text(name, 15f))
                    left.addView(text("Expected ${rs(w.optLong("expected_cash"))}" +
                        (if (shifts > 0) " · counted ${rs(w.optLong("counted_cash") - w.optLong("opening_float"))}" + (if (shifts > 1) " in $shifts shifts" else "") else "") +
                        (if (shifts > 0 && !closed) " · ${rs(w.optLong("open_expected_cash"))} since, not counted" else ""), 13f, R.color.muted))
                    addView(left, lp(0, weight = 1f))
                    if (closed) addView(text(signed(v), 15f, if (v < 0) R.color.danger else if (v > 0) R.color.warning else R.color.success, bold = true))
                    else addView(statusPill(if (shifts > 0) "Shift open" else "Not counted", R.color.warning, R.color.warning_soft))
                    // Count it here (only drawers of the branch this phone works in).
                    if (!closed && canCount && w.optInt("branch_id") == session.branchId) {
                        foreground = getDrawable(R.drawable.ripple_row)
                        setOnClickListener { countDrawer(w) }
                    }
                })
            }
        }

        purchases?.let { p ->
            card("Purchasing").apply {
                row("Goods received (${p.optInt("received_count")})", rs(p.optLong("received_amount")))
                if (p.optInt("reversed_count") > 0) row("Reversed (${p.optInt("reversed_count")})", "− ${rs(p.optLong("reversed_amount"))}")
                row("Paid to suppliers (${p.optInt("supplier_payments_count")})", rs(p.optLong("supplier_payments")))
                if (p.optLong("supplier_payments_cash") > 0) row("of which cash", rs(p.optLong("supplier_payments_cash")), muted = true)
            }
        }

        d.optJSONObject("stock")?.takeIf { it.optInt("adjustments") > 0 }?.let { st ->
            card("Stock corrections (${st.optInt("adjustments")})").apply {
                if (st.optLong("lost_value") > 0) row("Lost, damaged, expired", "− ${rs(st.optLong("lost_value"))}")
                if (st.optLong("written_off") > 0) row("of which expired", rs(st.optLong("written_off")), muted = true)
                if (st.optLong("found_value") > 0) row("Found", "+ ${rs(st.optLong("found_value"))}")
            }
        }

        val byBranch = d.optJSONArray("by_branch").objects()
        if (byBranch.isNotEmpty()) card("By branch").apply {
            byBranch.forEach { b ->
                val c = b.optJSONObject("cash") ?: JSONObject()
                row("${b.optString("code")}  ${b.optString("name")}", rs(b.optLong("net")), strong = true)
                if (b.optInt("bills") == 0 && c.optInt("drawers") == 0) note("No sales") else note("${plural(b.optInt("bills"), "bill")} · cash ${rs(c.optLong("expected"))} · drawers ${c.optInt("closed")}/${c.optInt("drawers")}" +
                    (if (c.optInt("closed") > 0 && c.optLong("variance") != 0L) " · ${signed(c.optLong("variance"))}" else ""),
                    if (c.optInt("closed") < c.optInt("drawers")) R.color.warning else R.color.muted)
            }
        }
    }

    /** Count a drawer and close its shift — what came since its last closing (POST /cash-closing). Final, like on the web. */
    private fun countDrawer(w: JSONObject) {
        if (w.optInt("pending_voids") > 0) {
            showError("Void requests waiting", "Settle ${plural(w.optInt("pending_voids"), "void request")} for ${w.optString("name")} first.")
            return
        }
        val expected = w.optLong("open_expected_cash")
        val shift = w.optInt("shifts") + 1
        val sheet = Sheet(this).title("Count ${w.optString("name")}'s drawer" + (if (shift > 1) " — shift $shift" else ""),
            "Cash expected ${rs(expected)}" + (if (shift > 1) " since the last closing" else ""))
        val counted = sheet.moneyInput("Cash counted (Rs.)", null)
        val float = sheet.moneyInput("Opening float in it (Rs.)", null, "0")
        val diff = text("", 15f, bold = true).also { sheet.body.addView(it, lp().apply { topMargin = dp(8) }) }
        val cards = w.optInt("open_card_count")
        val cardAmount = w.optLong("open_card_amount")
        sheet.section("Card machine: till took ${plural(cards, "card payment")} · ${rs(cardAmount)}")
        val slips = sheet.textInput("Card slips counted", null, if (cards > 0) "$cards at the till" else "Optional", type = android.text.InputType.TYPE_CLASS_NUMBER, max = 6)
        val settled = sheet.moneyInput("Settlement report total (Rs.)", null, if (cards > 0) "From the card machine" else "Optional")
        val cardDiff = text("", 14f, bold = true).also { sheet.body.addView(it, lp().apply { topMargin = dp(4) }) }
        val note = sheet.textInput("Note", null, "Optional", max = 255)
        val error = sheet.errorLine()
        fun update() {
            val c = counted.paisa().getOrNull() ?: return run { diff.text = "" }
            val f = float.paisa().getOrNull() ?: 0
            diff.text = signed(c - f - expected)
            diff.setTextColor(getColor(if (c - f - expected < 0) R.color.danger else if (c - f - expected > 0) R.color.warning else R.color.success))
        }
        fun updateCard() {
            val s = settled.paisa().getOrNull() ?: return run { cardDiff.text = "" }
            cardDiff.text = "Card: ${signed(s - cardAmount).replaceFirstChar { it.lowercase() }}"
            cardDiff.setTextColor(getColor(if (s < cardAmount) R.color.danger else if (s > cardAmount) R.color.warning else R.color.success))
        }
        listOf(counted, float, settled).forEach { it.addTextChangedListener(object : android.text.TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: android.text.Editable?) { update(); updateCard() }
        }) }
        sheet.button("Close drawer", keepOpen = true) {
            val c = counted.paisa().getOrElse { error.showError("Check the cash counted."); return@button }
                ?: run { error.showError("Type the cash you counted."); return@button }
            val f = float.paisa().getOrElse { error.showError("Check the float."); return@button } ?: 0
            val slipCount = slips.text.toString().trim().ifEmpty { null }?.toIntOrNull()
            val settledPaisa = settled.paisa().getOrElse { error.showError("Check the settlement total."); return@button }
            if (cards > 0 && (slipCount == null || settledPaisa == null)) { error.showError("Count the card slips and type the card machine's settlement total."); return@button }
            confirm("Close this drawer?", "Counted ${rs(c)}${if (f > 0) " with a ${rs(f)} float" else ""}: ${signed(c - f - expected).replaceFirstChar { it.lowercase() }}. This can't be changed afterwards.", "Close drawer") {
                working("Closing…", "Not closed") {
                    val r = api.post("/cash-closing", JSONObject().put("date", date).put("user_id", w.optInt("user_id")).put("counted_cash", c)
                        .put("opening_float", f).put("note", note.text.toString().trim().ifEmpty { JSONObject.NULL })
                        .put("card_slips", slipCount ?: JSONObject.NULL).put("card_settled", settledPaisa ?: JSONObject.NULL)) as JSONObject
                    sheet.dismiss()
                    if (Printers.current(this@DayEndActivity).kind != Printers.Kind.NONE) printClosing(r.optInt("id"))
                    toast(if (shift > 1) "Shift $shift closed" else "Drawer closed")
                    reload()
                }
            }
        }
        sheet.show()
    }

    /** The closing slip, as the server lays it out (GET /cash-closings/{id}/slip). */
    private fun printClosing(id: Int) {
        lifecycleScope.launch {
            val slip = runCatching { api.get("/cash-closings/$id/slip") as JSONObject }.getOrElse { return@launch toast("Slip not printed: ${it.message}") }
            val sub = slip.optJSONArray("subheading").let { a -> (0 until (a?.length() ?: 0)).map { a!!.optString(it) } }
            val rows = slip.optJSONArray("rows").objects().map { r -> EscPos.SlipRow(r.optString("left"), if (r.isNull("right")) null else r.optString("right"), r.optBoolean("bold")) }
            printSlip("closing slip") { profile -> EscPos.slip(profile, slip.optString("heading"), sub, rows) }
        }
    }

    /** Label / amount rows shared by Share and Print. */
    private fun summaryRows(d: JSONObject): List<EscPos.SlipRow> {
        val s = d.optJSONObject("sales") ?: JSONObject()
        val cash = d.optJSONObject("cash") ?: JSONObject()
        val rows = mutableListOf<EscPos.SlipRow>()
        fun add(l: String, r: String? = null, bold: Boolean = false) = rows.add(EscPos.SlipRow(l, r, bold))
        add("SALES")
        add("Bills", s.optInt("bills").toString())
        add("Gross", rs(s.optLong("gross")))
        if (s.optLong("discount") > 0) add("Discounts", "-" + rs(s.optLong("discount")))
        if (s.optLong("returns") > 0) add("Returns (${s.optInt("returns_count")})", "-" + rs(s.optLong("returns")))
        add("Net sales", rs(s.optLong("net")), bold = true)
        s.optLongOrNull("profit")?.let { add("Profit", rs(it)) }
        if (s.optLong("credit") > 0) add("On account", rs(s.optLong("credit")))
        if (s.optInt("voided_bills") > 0) add("Voided (${s.optInt("voided_bills")})", rs(s.optLong("voided_amount")))
        add("TAKINGS")
        d.optJSONArray("payments").objects().forEach { add(it.optString("label"), rs(it.optLong("net"))) }
        d.optJSONArray("receipts").objects().forEach { add("On accounts: ${it.optString("label")}", rs(it.optLong("amount"))) }
        add("CASH")
        add("Expected", rs(cash.optLong("expected")), bold = true)
        add("Drawers counted", "${cash.optInt("closed")}/${cash.optInt("drawers")}")
        if (d.optJSONArray("drawers").objects().any { it.optInt("shifts") > 0 }) {
            add("Counted (less floats)", rs(cash.optLong("counted") - cash.optLong("floats")))
            add("Difference", signed(cash.optLong("variance")), bold = true)
        }
        val several = d.optJSONArray("branches").objects().size > 1
        d.optJSONArray("drawers").objects().forEach { w ->
            val who = (if (several) w.optString("branch_code") + " " else "") + w.optString("name")
            add("  $who", when {
                w.optBoolean("closed") -> signed(w.optLong("variance"))
                w.optInt("shifts") > 0 -> "${signed(w.optLong("variance"))}, shift open"
                else -> "not counted"
            })
        }
        d.optJSONObject("purchases")?.let { p ->
            add("PURCHASING")
            add("Received (${p.optInt("received_count")})", rs(p.optLong("received_amount")))
            add("Paid to suppliers", rs(p.optLong("supplier_payments")))
        }
        d.optJSONArray("by_branch").objects().takeIf { it.isNotEmpty() }?.let { list ->
            add("BY BRANCH")
            list.forEach { add(it.optString("code") + " " + it.optString("name"), rs(it.optLong("net"))) }
        }
        return rows
    }

    private fun heading(d: JSONObject): List<String> = listOf(
        Time.parse(d.optString("date") + "T12:00:00+05:00")?.let { Time.dayLong(it) } ?: d.optString("date"),
        scopeLabel,
    )

    private fun share(d: JSONObject) {
        val body = StringBuilder("*Day end* — ${heading(d).joinToString(" · ")}\n")
        summaryRows(d).forEach { r ->
            when (r.right) {
                null -> body.append("\n*${r.left.lowercase().replaceFirstChar { it.uppercase() }}*\n")
                else -> body.append(if (r.bold) "*${r.left.trim()}: ${r.right}*\n" else "${r.left.trim()}: ${r.right}\n")
            }
        }
        startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).apply {
            type = "text/plain"
            putExtra(Intent.EXTRA_TEXT, body.toString().trim())
        }, "Share day end"))
    }

    private fun print(d: JSONObject) = printSlip("day end") { profile -> EscPos.slip(profile, "Day end", heading(d), summaryRows(d)) }
}

fun JSONObject.optDoubleOrNull(key: String): Double? = if (!has(key) || isNull(key)) null else optDouble(key)

fun fmt1(d: Double): String = if (d % 1.0 == 0.0) d.toLong().toString() else String.format(Locale.US, "%.1f", d)
