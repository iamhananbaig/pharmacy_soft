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
import kotlinx.coroutines.launch
import org.json.JSONObject

/** Pending void requests of this branch, for users with sales:void-approve. */
class VoidsActivity : BaseActivity() {

    private val adapter = VoidsAdapter()
    private lateinit var state: StateView

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        if (!session.can("sales:void-approve")) { finish(); return }
        setContentView(R.layout.activity_list)
        topBar("Void requests")
        addTopAction(R.drawable.ic_refresh, "Refresh") { load() }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
        state = StateView(window.decorView)
        findViewById<RecyclerView>(R.id.list).apply {
            layoutManager = LinearLayoutManager(this@VoidsActivity)
            adapter = this@VoidsActivity.adapter
            itemAnimator = null
        }
        load()
    }

    private fun load() {
        if (adapter.itemCount == 0) state.loading("Loading requests…") else busy(true)
        lifecycleScope.launch {
            try {
                val json = api.get("/void-requests", mapOf("status" to "pending", "per_page" to 100)) as JSONObject
                val requests = json.optJSONArray("data").objects()
                adapter.submit(requests)
                val total = json.optInt("total", requests.size)
                busy(false)
                topSummary(if (total == 0) null else "$total waiting · ${rs(requests.sumOf { it.optJSONObject("sale")?.optLong("total") ?: 0L })}")
                if (requests.isEmpty()) {
                    state.empty(R.drawable.ic_check, "All caught up", "Void requests from cashiers show up here for you to approve or reject.", "Refresh") { load() }
                } else {
                    state.hide()
                }
            } catch (e: Exception) {
                busy(false)
                if (handleAuth(e)) return@launch
                adapter.submit(emptyList())
                state.error(e) { load() }
            }
        }
    }

    private inner class VoidsAdapter : RecyclerView.Adapter<VoidsAdapter.Holder>() {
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
            val sale = r.optJSONObject("sale") ?: JSONObject()
            val saleId = sale.optInt("id")
            val number = sale.optString("number")
            val total = sale.optLong("total")
            val requester = r.optString("requested_by")
            h.title.text = "$number  ·  ${Time.shortDayClock(sale.optString("created_at"))}"
            h.items.text = "$requester: “${r.optString("reason")}”" + (sale.optStringOrNull("cashier")?.let { "\nSold by $it" } ?: "")
            h.items.maxLines = 4
            h.amount.text = rs(total)
            h.status.text = "Review"
            h.status.setTextColor(getColor(R.color.warning))
            h.status.backgroundTintList = ColorStateList.valueOf(getColor(R.color.warning_soft))
            h.status.visibility = View.VISIBLE
            h.itemView.setOnClickListener {
                reviewVoid(r.optInt("id"), number, total, requester, r.optString("reason")) { load() }
            }
        }
    }

    /**
     * Approve or reject. Approving puts the stock back and takes the bill off the takings,
     * so it asks once more. Approval is refused for an earlier day or a closed drawer.
     */
    private fun reviewVoid(requestId: Int, number: String, total: Long, requester: String, reason: String, onDone: () -> Unit) {
        val sheet = Sheet(this).title("Void $number?", "${rs(total)} · requested by $requester")
        sheet.body.addView(text(reason.ifEmpty { "No reason given" }, 16f).apply {
            setBackgroundResource(R.drawable.status_pill)
            setPadding(dp(14), dp(12), dp(14), dp(12))
        }, lp())
        sheet.body.addView(label("Note for the cashier (optional)"))
        val note = field("e.g. Checked with the customer", android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_FLAG_CAP_SENTENCES)
        sheet.body.addView(note)

        fun send(action: String) {
            lifecycleScope.launch {
                try {
                    val body = JSONObject()
                    note.text.toString().trim().takeIf { it.isNotEmpty() }?.let { body.put("note", it) }
                    api.post("/void-requests/$requestId/$action", body)
                    toast(if (action == "approve") "$number voided" else "Void request rejected")
                } catch (e: Exception) {
                    fail("Not saved", e)
                }
                onDone()
            }
        }

        sheet.button("Approve void", ButtonKind.DANGER) {
            hideKeyboard()
            confirm("Approve the void?", "$number's stock goes back and ${rs(total)} is taken off the takings. This can't be undone.", "Approve", danger = true) { send("approve") }
        }
        sheet.button("Reject request", ButtonKind.SECONDARY) { hideKeyboard(); send("reject") }
        sheet.show()
    }
}
