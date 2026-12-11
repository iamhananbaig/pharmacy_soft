package com.pharmacysoft.pos

import android.content.res.ColorStateList
import android.os.Bundle
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.widget.TextView
import androidx.lifecycle.lifecycleScope
import androidx.recyclerview.widget.LinearLayoutManager
import androidx.recyclerview.widget.RecyclerView
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject

/**
 * Discounts over the branch limit that cashiers asked for (sales:discount-override). The
 * till sees the answer within seconds. Refreshes itself while open.
 */
class DiscountApprovalsActivity : BaseActivity() {

    private val adapter = RequestsAdapter()
    private lateinit var state: StateView
    private var autoRefresh: Job? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        if (!session.can("sales:discount-override")) { finish(); return }
        setContentView(R.layout.activity_list)
        topBar("Discount approvals")
        addTopAction(R.drawable.ic_refresh, "Refresh") { load() }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
        state = StateView(window.decorView)
        findViewById<RecyclerView>(R.id.list).apply {
            layoutManager = LinearLayoutManager(this@DiscountApprovalsActivity)
            adapter = this@DiscountApprovalsActivity.adapter
            itemAnimator = null
        }
    }

    override fun onResume() {
        super.onResume()
        if (!::state.isInitialized) return
        autoRefresh?.cancel()
        autoRefresh = lifecycleScope.launch { while (true) { load(); delay(10000) } }
    }

    override fun onPause() {
        super.onPause()
        autoRefresh?.cancel()
    }

    private fun load() {
        if (adapter.itemCount == 0) state.loading("Loading requests…")
        lifecycleScope.launch {
            try {
                val requests = (api.get("/discount-requests", mapOf("status" to "pending")) as JSONArray).objects()
                adapter.submit(requests)
                topSummary(if (requests.isEmpty()) null else "${requests.size} waiting")
                if (requests.isEmpty()) {
                    state.empty(R.drawable.ic_check, "All caught up", "When a cashier gives more discount than the branch allows, the request shows up here.", "Refresh") { load() }
                } else {
                    state.hide()
                }
            } catch (e: Exception) {
                if (handleAuth(e)) return@launch
                adapter.submit(emptyList())
                state.error(e) { load() }
            }
        }
    }

    private inner class RequestsAdapter : RecyclerView.Adapter<RequestsAdapter.Holder>() {
        private var requests = listOf<JSONObject>()

        fun submit(list: List<JSONObject>) { requests = list; notifyDataSetChanged() }

        inner class Holder(v: View) : RecyclerView.ViewHolder(v) {
            val title: TextView = v.findViewById(R.id.title)
            val items: TextView = v.findViewById(R.id.items)
            val amount: TextView = v.findViewById(R.id.amount)
            val status: TextView = v.findViewById(R.id.status)
        }

        override fun onCreateViewHolder(parent: ViewGroup, viewType: Int) =
            Holder(LayoutInflater.from(parent.context).inflate(R.layout.item_sale, parent, false).also { Fonts.apply(it) })

        override fun getItemCount() = requests.size

        override fun onBindViewHolder(h: Holder, position: Int) {
            val r = requests[position]
            h.title.text = "${r.optString("requested_by")}  ·  ${Time.shortDayClock(r.optString("created_at"))}"
            h.items.text = "${pct(r.optDouble("discount_percent"))}% off a ${rs(r.optLong("gross"))} bill (limit ${pct(r.optDouble("limit_percent"))}%)" +
                (r.optStringOrNull("note")?.let { "\n“$it”" } ?: "")
            h.items.maxLines = 4
            h.amount.text = "-" + rs(r.optLong("discount"))
            h.status.text = "Review"
            h.status.setTextColor(getColor(R.color.warning))
            h.status.backgroundTintList = ColorStateList.valueOf(getColor(R.color.warning_soft))
            h.status.visibility = View.VISIBLE
            h.itemView.setOnClickListener { review(r) }
        }
    }

    private fun pct(d: Double) = if (d % 1.0 == 0.0) d.toLong().toString() else d.toString()

    private fun review(r: JSONObject) {
        val id = r.getInt("id")
        val sheet = Sheet(this).title("${rs(r.optLong("discount"))} off?", "${r.optString("requested_by")} · ${pct(r.optDouble("discount_percent"))}% of ${rs(r.optLong("gross"))}")
        val lines = r.optJSONArray("lines").objects().joinToString("\n") { l ->
            val own = l.optDouble("discount_percent").takeIf { it > 0 }?.let { " -${pct(it)}%" } ?: ""
            val share = l.optLong("bill_discount").takeIf { it > 0 }?.let { " (bill -${rs(it)})" } ?: ""
            (if (l.optBoolean("over_limit")) "▲ " else "• ") + "${l.optString("name")} · ${l.optInt("quantity")} ${l.optString("unit")}$own$share = ${rs(l.optLong("total"))}"
        }
        val bill = r.optJSONObject("bill_discount")?.let { b ->
            "\nBill discount: " + if (b.optString("type") == "percent") "${pct(b.optDouble("value"))}%" else rs(b.optDouble("value").toLong())
        } ?: ""
        sheet.message(lines + bill + (r.optStringOrNull("note")?.let { "\n\n“$it”" } ?: ""))
        sheet.body.addView(label("Note (optional)"))
        val note = field("e.g. Regular customer", android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_FLAG_CAP_SENTENCES)
        sheet.body.addView(note)
        fun send(action: String) {
            hideKeyboard()
            lifecycleScope.launch {
                try {
                    val body = JSONObject()
                    note.text.toString().trim().takeIf { it.isNotEmpty() }?.let { body.put("note", it) }
                    api.post("/discount-requests/$id/$action", body)
                    toast(if (action == "approve") "Approved — the till can sell it now" else "Turned down")
                } catch (e: Exception) {
                    fail("Not saved", e)
                }
                load()
            }
        }
        sheet.button("Approve") { send("approve") }
        sheet.button("Turn down", ButtonKind.SECONDARY) { send("reject") }
        sheet.show()
    }
}
