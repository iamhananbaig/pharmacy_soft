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

/**
 * Void and return requests of this branch. Approvers see what waits for them (voids with
 * sales:void-approve, returns with sales:return-approve) and approve or reject; other staff see
 * their own return requests — "approved" means give the refund now.
 */
class VoidsActivity : BaseActivity() {

    private val adapter = VoidsAdapter()
    private lateinit var state: StateView
    private val voidApprover get() = session.can("sales:void-approve")
    private val returnApprover get() = session.can("sales:return-approve")

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        if (!(voidApprover || returnApprover || session.can("sales:create") || session.can("sales:return"))) { finish(); return }
        setContentView(R.layout.activity_list)
        topBar("Void & return requests")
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

    override fun onResume() { super.onResume(); if (::state.isInitialized && adapter.itemCount > 0) load() }

    private fun load() {
        if (adapter.itemCount == 0) state.loading("Loading requests…") else busy(true)
        lifecycleScope.launch {
            try {
                val voids = if (voidApprover) (api.get("/void-requests", mapOf("status" to "pending", "per_page" to 100)) as JSONObject)
                    .optJSONArray("data").objects().onEach { it.put("_kind", "void") } else emptyList()
                // Approvers: what waits. Others: their own recent requests, any status.
                val returns = (api.get("/return-requests", if (returnApprover) mapOf("status" to "pending", "per_page" to 100) else mapOf("per_page" to 30)) as JSONObject)
                    .optJSONArray("data").objects().onEach { it.put("_kind", "return") }
                val all = voids + returns
                adapter.submit(all)
                busy(false)
                val waiting = all.count { it.optString("status") == "pending" }
                topSummary(if (waiting == 0) null else "$waiting waiting")
                if (all.isEmpty()) {
                    state.empty(R.drawable.ic_check, "All caught up",
                        if (voidApprover || returnApprover) "Void and return requests from staff show up here for you to approve or reject."
                        else "Your return requests show up here. Give a refund only once it says Approved.", "Refresh") { load() }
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
            val number = sale.optString("number")
            val requester = r.optString("requested_by")
            val status = r.optString("status")
            h.items.maxLines = 5
            if (r.optString("_kind") == "return") {
                val amount = r.optJSONObject("return")?.optLong("total") ?: r.optLong("amount")
                val what = r.optJSONArray("items").objects().joinToString(", ") { "${it.optString("quantity")} ${it.optString("unit")} ${it.optString("product")}".trim() }
                h.title.text = "Return · $number"
                h.items.text = "$what\n$requester: “${r.optString("reason")}” · ${Time.shortDayClock(r.optString("created_at"))}" +
                    (if (status == "approved" && !returnApprover && r.optString("refund_method") == "cash") "\nApproved — give the customer ${rs(amount)} cash" else "") +
                    (r.optStringOrNull("review_note")?.let { "\nNote: $it" } ?: "")
                h.amount.text = "−${rs(amount)}"
                pill(h, when (status) { "pending" -> if (returnApprover) "Review" else "Waiting"; "approved" -> "Approved"; "rejected" -> "Rejected"; else -> "Withdrawn" },
                    when (status) { "pending" -> R.color.warning; "approved" -> R.color.success; else -> R.color.muted },
                    when (status) { "pending" -> R.color.warning_soft; "approved" -> R.color.success_soft; else -> R.color.surface })
                h.itemView.setOnClickListener {
                    if (status != "pending") return@setOnClickListener
                    if (returnApprover) reviewReturn(r) { load() } else withdrawReturn(r) { load() }
                }
            } else {
                val total = sale.optLong("total")
                h.title.text = "Void · $number  ·  ${Time.shortDayClock(sale.optString("created_at"))}"
                h.items.text = "$requester: “${r.optString("reason")}”" + (sale.optStringOrNull("cashier")?.let { "\nSold by $it" } ?: "")
                h.amount.text = rs(total)
                pill(h, "Review", R.color.warning, R.color.warning_soft)
                h.itemView.setOnClickListener { reviewVoid(r.optInt("id"), number, total, requester, r.optString("reason")) { load() } }
            }
        }

        private fun pill(h: Holder, label: String, color: Int, soft: Int) {
            h.status.text = label
            h.status.setTextColor(getColor(color))
            h.status.backgroundTintList = ColorStateList.valueOf(getColor(soft))
            h.status.visibility = View.VISIBLE
        }
    }

    /** Approve (the return is made: stock back, refund by the person who asked) or reject. */
    private fun reviewReturn(r: JSONObject, onDone: () -> Unit) {
        val id = r.optInt("id")
        val number = r.optJSONObject("sale")?.optString("number") ?: ""
        val amount = r.optLong("amount")
        val sheet = Sheet(this).title("Return on $number?", "About ${rs(amount)} · ${r.optString("refund_label")} · asked by ${r.optString("requested_by")}")
        r.optJSONArray("items").objects().forEach { sheet.body.addView(text("${it.optString("quantity")} ${it.optString("unit")}  ${it.optString("product")}", 15f)) }
        sheet.body.addView(text(r.optString("reason").ifEmpty { "No reason given" }, 16f).apply {
            setBackgroundResource(R.drawable.status_pill)
            setPadding(dp(14), dp(12), dp(14), dp(12))
        }, lp().apply { topMargin = dp(8) })
        sheet.body.addView(label("Note (optional)"))
        val note = field("e.g. Checked the strip", android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_FLAG_CAP_SENTENCES)
        sheet.body.addView(note)
        fun send(action: String) {
            lifecycleScope.launch {
                try {
                    val body = JSONObject()
                    note.text.toString().trim().takeIf { it.isNotEmpty() }?.let { body.put("note", it) }
                    val res = api.post("/return-requests/$id/$action", body) as JSONObject
                    toast(if (action == "approve") "${res.optJSONObject("return")?.optString("number")}: refund ${rs(res.optJSONObject("return")?.optLong("total") ?: 0)}" else "Return request rejected")
                } catch (e: Exception) {
                    fail("Not saved", e)
                }
                onDone()
            }
        }
        sheet.button("Approve return", ButtonKind.DANGER) {
            hideKeyboard()
            confirm("Approve the return?", "The items go back into stock and about ${rs(amount)} is refunded. This can't be undone.", "Approve", danger = true) { send("approve") }
        }
        sheet.button("Reject request", ButtonKind.SECONDARY) { hideKeyboard(); send("reject") }
        sheet.show()
    }

    private fun withdrawReturn(r: JSONObject, onDone: () -> Unit) {
        confirm("Withdraw this request?", "The return on ${r.optJSONObject("sale")?.optString("number")} won't be made.", "Withdraw") {
            lifecycleScope.launch {
                try { api.post("/return-requests/${r.optInt("id")}/cancel"); toast("Withdrawn") } catch (e: Exception) { fail("Not withdrawn", e) }
                onDone()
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
