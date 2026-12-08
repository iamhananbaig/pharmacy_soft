package com.pharmacysoft.pos

import android.content.Intent
import android.os.Bundle
import android.text.Editable
import android.text.TextWatcher
import android.view.Gravity
import android.view.KeyEvent
import android.view.View
import android.view.inputmethod.EditorInfo
import android.widget.EditText
import android.widget.LinearLayout
import androidx.activity.result.contract.ActivityResultContracts
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONObject

/**
 * Price & stock check (scan or search: prices per pack, batches with expiry, rack, other
 * branches), plus low-stock and expiring lists for `stock:view`. With `stock:adjust` a
 * batch can be corrected (damaged, lost, found…) or written off near expiry; with
 * `stock:levels` the minimum / maximum and rack are set here.
 */
class StockActivity : InventoryActivity() {
    private enum class Tab(val label: String) { CHECK("Check"), LOW("Low stock"), EXPIRY("Expiring") }

    private lateinit var search: EditText
    private lateinit var content: LinearLayout
    private lateinit var filters: LinearLayout
    private lateinit var state: StateView
    private var tab = Tab.CHECK
    private var searchJob: Job? = null
    private val scanner = HardwareScanReceiver { check(code = it) }

    private val scanOne = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { r ->
        r.data?.getStringExtra(ScanActivity.EXTRA_CODE)?.let { check(code = it) }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!requireSession()) return
        setContentView(R.layout.activity_stock)
        topBar("Price & stock", back = !isTaskRoot)
        topSummary(session.branch?.name)
        if (canAddProduct) addTopAction(R.drawable.ic_add, "Add product") { newProduct(null) { check(productId = it.getInt("id")) } }
        addTopAction(R.drawable.ic_menu, "More") { showMenu() }
        search = findViewById(R.id.search)
        content = findViewById(R.id.content)
        filters = findViewById(R.id.filters)
        state = StateView(window.decorView)

        findViewById<View>(R.id.camera).setOnClickListener {
            scanOne.launch(Intent(this, ScanActivity::class.java).putExtra(ScanActivity.EXTRA_CONTINUOUS, false))
        }
        search.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) { if (tab == Tab.CHECK) scheduleSearch(s.toString().trim()) else scheduleList() }
        })
        search.setOnEditorActionListener { _, actionId, event ->
            val enter = actionId == EditorInfo.IME_ACTION_SEARCH || (event?.keyCode == KeyEvent.KEYCODE_ENTER && event.action == KeyEvent.ACTION_DOWN)
            if (enter && tab == Tab.CHECK) search.text.toString().trim().takeIf { it.isNotEmpty() }?.let { q ->
                if (q.length >= 6 && q.all { it.isDigit() } || q.startsWith("]") || q.startsWith("(01)") || q.contains('\u001d')) check(code = q) else firstMatch(q)
            }
            enter
        }
        renderTabs()
        showTab()
    }

    override fun onResume() { super.onResume(); if (::search.isInitialized) scanner.register(this) }
    override fun onPause() { super.onPause(); scanner.unregister(this) }

    private fun renderTabs() {
        filters.removeAllViews()
        val tabs = if (session.can("stock:view")) Tab.entries else listOf(Tab.CHECK)
        findViewById<View>(R.id.filtersScroll).visibility = if (tabs.size > 1) View.VISIBLE else View.GONE
        tabs.forEach { t -> filters.addView(chip(t.label, t == tab) { if (tab != t) { tab = t; renderTabs(); showTab() } }) }
    }

    private fun showTab() {
        content.removeAllViews()
        search.setText("")
        findViewById<View>(R.id.camera).visibility = if (tab == Tab.CHECK) View.VISIBLE else View.GONE
        search.hint = if (tab == Tab.CHECK) "Scan, or type a name or code" else "Filter by name"
        when (tab) {
            Tab.CHECK -> state.empty(R.drawable.ic_barcode, "Scan a pack", "Or type a medicine name to see its price, stock, batches and rack.")
            else -> loadList()
        }
    }

    // ── Check ──

    private fun scheduleSearch(q: String) {
        searchJob?.cancel()
        if (q.length < 2) return
        searchJob = lifecycleScope.launch {
            delay(300)
            try {
                val res = api.get("/products", mapOf("search" to q, "per_page" to 15)) as JSONObject
                val products = res.optJSONArray("data").objects()
                content.removeAllViews()
                if (products.isEmpty()) { state.empty(R.drawable.ic_search, "No match", "Nothing matches “$q”."); return@launch }
                state.hide()
                products.forEach { p ->
                    content.addView(menuRow(R.drawable.ic_package, p.optString("display_name", p.optString("name")), p.optString("code")) {
                        hideKeyboard(); check(productId = p.getInt("id"))
                    })
                }
            } catch (e: Exception) {
                if (!handleAuth(e)) state.error(e) { scheduleSearch(q) }
            }
        }
    }

    private fun firstMatch(q: String) {
        lifecycleScope.launch {
            try {
                val first = (api.get("/products", mapOf("search" to q, "per_page" to 1)) as JSONObject).optJSONArray("data").objects().firstOrNull()
                if (first == null) state.empty(R.drawable.ic_search, "No match", "Nothing matches “$q”.") else check(productId = first.getInt("id"))
            } catch (e: Exception) {
                fail("Search failed", e)
            }
        }
    }

    private fun check(code: String? = null, productId: Int? = null) {
        if (tab != Tab.CHECK) { tab = Tab.CHECK; renderTabs() }
        searchJob?.cancel()
        state.loading("Looking up…")
        lifecycleScope.launch {
            try {
                val r = api.get("/stock/check", mapOf("code" to code, "product_id" to productId)) as JSONObject
                search.setText("")
                hideKeyboard()
                renderCheck(r)
            } catch (e: Exception) {
                if (handleAuth(e)) return@launch
                if (e is ApiException && e.status == 404) {
                    val barcode = e.body?.optStringOrNull("barcode")
                    if (canAddProduct && code != null) state.empty(R.drawable.ic_barcode, "Not found", "No product has this barcode yet.", "Add product") {
                        newProduct(barcode ?: code) { check(productId = it.getInt("id")) }
                    } else state.empty(R.drawable.ic_barcode, "Not found", e.message)
                }
                else state.error(e) { check(code, productId) }
            }
        }
    }

    private fun renderCheck(r: JSONObject) {
        state.hide()
        content.removeAllViews()
        val p = PosProduct.from(r)
        val product = r.optJSONObject("product") ?: JSONObject()
        content.addView(text(r.optString("name") + if (product.optBoolean("is_prescription")) "  Rx" else "", 22f, bold = true))
        content.addView(text(listOfNotNull(r.optString("code"), r.optStringOrNull("generic"), r.optStringOrNull("manufacturer"), r.optStringOrNull("rack")?.let { "Rack $it" }).joinToString(" · "), 14f, R.color.muted)
            .apply { setPadding(0, dp(2), 0, dp(12)) })
        val productId = product.optIntOrNull("id")
        if (canAddProduct && productId != null) content.addView(text("Edit product — name, packs, barcodes, prices", 14f, R.color.primary, bold = true).apply {
            setPadding(0, 0, 0, dp(12))
            setOnClickListener { editProduct(productId) { check(productId = productId) } }
        })

        // Prices per pack (this branch)
        val prices = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        val scannedUnit = r.optIntOrNull("product_unit_id")
        r.optJSONArray("prices").objects().forEach { u ->
            val box = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                setBackgroundResource(if (u.optInt("product_unit_id") == scannedUnit) R.drawable.tile_selected else R.drawable.card)
                setPadding(dp(12), dp(10), dp(12), dp(10))
            }
            box.addView(text(u.optString("name") + (u.optInt("multiplier").takeIf { it > 1 }?.let { " ×$it" } ?: ""), 13f, R.color.muted))
            box.addView(text(u.optLongOrNull("price")?.let { rs(it) } ?: "—", 20f, bold = true, money = true))
            prices.addView(box, lp(0, weight = 1f).apply { marginEnd = dp(8) })
        }
        content.addView(prices)

        val sellable = r.optLong("sellable")
        val status = r.optString("status")
        content.addView(label("In stock here"))
        content.addView(text(p.describe(sellable), 20f, if (status == "low" || status == "out") R.color.danger else R.color.text, bold = true))
        val levels = listOfNotNull(r.optLongOrNull("min_stock")?.takeIf { it > 0 }?.let { "Minimum ${p.describe(it)}" },
            r.optLongOrNull("max_stock")?.takeIf { it > 0 }?.let { "maximum ${p.describe(it)}" }).joinToString(" · ")
        if (levels.isNotEmpty()) content.addView(text(levels, 13f, R.color.muted))
        if (session.can("stock:levels")) {
            content.addView(text(if (levels.isEmpty()) "Set minimum stock and rack" else "Change minimum, maximum or rack", 14f, R.color.primary, bold = true).apply {
                setPadding(0, dp(8), 0, dp(4))
                setOnClickListener { editLevels(r) }
            })
        }
        r.optJSONObject("gs1")?.let { g ->
            content.addView(text("Scanned pack: batch ${g.optString("batch_no", "—")}, expiry ${g.optStringOrNull("expiry_date") ?: "—"}", 14f, R.color.primary).apply { setPadding(0, dp(6), 0, 0) })
        }

        val batches = r.optJSONArray("batches").objects()
        if (batches.isNotEmpty()) {
            content.addView(label(if (session.can("stock:adjust")) "Batches — tap one to correct it" else "Batches (first to expire first)"))
            batches.forEach { b ->
                val expired = b.optBoolean("expired")
                val days = b.optIntOrNull("days_left")
                val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL; setBackgroundResource(R.drawable.card); setPadding(dp(12), dp(10), dp(12), dp(10)) }
                val left = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
                left.addView(text(b.optStringOrNull("batch_no") ?: "No batch no.", 15f, bold = true))
                left.addView(text(b.optStringOrNull("expiry_date")?.let { "Expires ${Dates.expiry(it)}" + (days?.let { d -> if (expired) " · EXPIRED" else " · $d days" } ?: "") } ?: "No expiry", 13f,
                    if (expired) R.color.danger else if (days != null && days <= 90) R.color.warning else R.color.muted))
                row.addView(left, lp(0, weight = 1f))
                row.addView(text(p.describe(b.optLong("qty_on_hand")), 15f, bold = true))
                if (session.can("stock:adjust")) {
                    row.foreground = getDrawable(R.drawable.ripple_row)
                    row.setOnClickListener { batchActions(r, b) }
                }
                content.addView(row, lp().apply { bottomMargin = dp(6) })
            }
        }

        val others = r.optJSONArray("other_branches").objects()
        if (others.isNotEmpty()) {
            content.addView(label("Other branches"))
            content.addView(text(others.joinToString("  ·  ") { "${it.optString("code")} ${if (it.optLong("sellable") > 0) p.describe(it.optLong("sellable")) else "none"}" }, 15f))
        }
        findViewById<android.widget.ScrollView>(R.id.scroll).scrollTo(0, 0)
    }

    // ── Corrections ──

    private fun batchActions(r: JSONObject, b: JSONObject) {
        val packs = Packs.of(r)
        val expired = b.optBoolean("expired")
        val days = b.optIntOrNull("days_left")
        val sheet = Sheet(this).title("Batch ${b.optStringOrNull("batch_no") ?: "without a number"}",
            listOfNotNull(Dates.expiry(b.optStringOrNull("expiry_date"))?.let { if (expired) "Expired $it" else "Expires $it" }, "${packs.describe(b.optLong("qty_on_hand"))} here").joinToString(" · "))
        sheet.body.addView(menuRow(R.drawable.ic_remove, "Remove damaged or lost packs") { sheet.dismiss(); adjust(r, b, remove = true) })
        if (!expired) sheet.body.addView(menuRow(R.drawable.ic_add, "Add packs found") { sheet.dismiss(); adjust(r, b, remove = false) })
        if (expired || (days != null && days <= 180)) {
            sheet.body.addView(menuRow(R.drawable.ic_expiry, "Write off the whole batch (expiry)", color = R.color.danger) { sheet.dismiss(); writeOff(r, b) })
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    private fun adjust(r: JSONObject, b: JSONObject, remove: Boolean) {
        val packs = Packs.of(r)
        val onHand = b.optLong("qty_on_hand")
        val sheet = Sheet(this).title(if (remove) "Remove from stock" else "Add found stock", "${r.optString("name")} · batch ${b.optStringOrNull("batch_no") ?: "—"} · ${packs.describe(onHand)} here")
        val reasons = if (remove) listOf("damaged" to "Damaged", "lost" to "Lost / missing", "correction" to "Wrong count", "other" to "Other")
            else listOf("found" to "Found", "correction" to "Wrong count", "other" to "Other")
        var reason = reasons.first().first
        sheet.section("Why")
        val chips = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        fun renderReasons() {
            chips.removeAllViews()
            reasons.forEach { (key, label) -> chips.addView(chip(label, key == reason) { reason = key; renderReasons() }) }
        }
        renderReasons()
        sheet.body.addView(android.widget.HorizontalScrollView(this).apply { isHorizontalScrollBarEnabled = false; addView(chips) })
        // Loose units by default: damage is usually a strip or a few tablets, not a box.
        val pack = sheet.packChips("Counted in", packs, packs.all.firstOrNull())
        val qty = Stepper(1, min = 1)
        sheet.section("How many"); sheet.body.addView(qty.view)
        val note = sheet.textInput("Note (optional)", "", "What happened", android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 500)
        val error = sheet.errorLine()
        sheet.button(if (remove) "Remove" else "Add", if (remove) ButtonKind.DANGER else ButtonKind.PRIMARY, keepOpen = true) {
            val base = qty.read().toLong() * (pack()?.multiplier ?: 1)
            if (base <= 0) return@button error.showError("Enter how many.")
            if (remove && base > onHand) return@button error.showError("Only ${packs.describe(onHand)} of this batch is here.")
            hideKeyboard()
            working("Saving…") {
                api.post("/stock/adjustments", JSONObject().put("reason", reason).put("note", note.text.toString().trim().ifEmpty { JSONObject.NULL })
                    .put("items", org.json.JSONArray().put(JSONObject().put("batch_id", b.getInt("id")).put("qty", if (remove) -base else base))))
                sheet.dismiss()
                toast(if (remove) "Removed ${packs.describe(base)}" else "Added ${packs.describe(base)}")
                check(productId = r.getInt("product_id"))
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    private fun writeOff(r: JSONObject, b: JSONObject) {
        val packs = Packs.of(r)
        confirm("Write off batch ${b.optStringOrNull("batch_no") ?: ""}?",
            "Removes all ${packs.describe(b.optLong("qty_on_hand"))} of ${r.optString("name")} from stock as expired. Return it to the supplier on the web instead if they take it back.",
            "Write off", danger = true) {
            working("Writing off…", "Not written off") {
                api.post("/stock/write-offs", JSONObject().put("batch_ids", org.json.JSONArray().put(b.getInt("id"))))
                toast("Written off")
                check(productId = r.getInt("product_id"))
            }
        }
    }

    private fun editLevels(r: JSONObject) {
        val packs = Packs.of(r)
        val min = r.optLong("min_stock")
        val max = r.optLongOrNull("max_stock")
        // Show the levels in the biggest pack they divide into evenly (2 Box, not 200 Tablet).
        val start = packs.all.sortedByDescending { it.multiplier }.firstOrNull { p -> min % p.multiplier == 0L && (max ?: 0L) % p.multiplier == 0L && (min > 0 || p == packs.purchase) }
            ?: packs.all.firstOrNull()
        val mult = { p: Pack? -> (p?.multiplier ?: 1).toLong() }
        val sheet = Sheet(this).title("Stock levels", "${r.optString("name")} · reorder when stock falls to the minimum")
        val minField = field("0", android.text.InputType.TYPE_CLASS_NUMBER, 7).apply { setText((min / mult(start)).toString()) }
        val maxField = field("None", android.text.InputType.TYPE_CLASS_NUMBER, 7).apply { setText(max?.let { (it / mult(start)).toString() }.orEmpty()) }
        val pack = sheet.packChips("In", packs, start)
        sheet.pair("Minimum" to minField, "Maximum (optional)" to maxField)
        val rack = sheet.textInput("Rack", r.optStringOrNull("rack"), "e.g. A3", android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS, 30)
        val error = sheet.errorLine()
        sheet.button("Save", keepOpen = true) {
            val m = mult(pack())
            val minN = minField.text.toString().trim().ifEmpty { "0" }.toLongOrNull()
            val maxText = maxField.text.toString().trim()
            val maxN = if (maxText.isEmpty()) null else maxText.toLongOrNull()
            if (minN == null || minN < 0 || (maxText.isNotEmpty() && maxN == null)) return@button error.showError("Enter whole numbers.")
            if (maxN != null && maxN < minN) return@button error.showError("The maximum can't be under the minimum.")
            hideKeyboard()
            working("Saving…") {
                api.put("/stock/levels", JSONObject().put("items", org.json.JSONArray().put(JSONObject()
                    .put("product_id", r.getInt("product_id")).put("min_stock", minN * m)
                    .put("max_stock", maxN?.let { it * m } ?: JSONObject.NULL)
                    .put("rack", rack.text.toString().trim().ifEmpty { JSONObject.NULL }))))
                sheet.dismiss()
                toast("Saved")
                check(productId = r.getInt("product_id"))
            }
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    // ── Low stock / expiring ──

    private fun scheduleList() {
        searchJob?.cancel()
        searchJob = lifecycleScope.launch { delay(300); loadList() }
    }

    private fun loadList() {
        val q = search.text.toString().trim()
        if (content.childCount == 0) state.loading("Loading…") else busy(true)
        lifecycleScope.launch {
            try {
                content.removeAllViews()
                if (tab == Tab.LOW) {
                    val rows = (api.get("/stock", mapOf("status" to "low", "search" to q, "per_page" to 100)) as JSONObject).optJSONArray("data").objects() +
                        (api.get("/stock", mapOf("status" to "out", "search" to q, "per_page" to 100)) as JSONObject).optJSONArray("data").objects()
                    if (rows.isEmpty()) state.empty(R.drawable.ic_check, "Nothing is low", "Products at or under their minimum show up here.") else state.hide()
                    rows.forEach { r ->
                        val p = PosProduct.from(r)
                        val sellable = r.optLong("sellable")
                        content.addView(menuRow(R.drawable.ic_package, r.optString("name"),
                            if (sellable == 0L) "OUT" else p.describe(sellable) + (r.optLongOrNull("min_stock")?.let { " / min ${p.describe(it)}" } ?: ""),
                            color = if (sellable == 0L) R.color.danger else R.color.text) { tab = Tab.CHECK; renderTabs(); check(productId = r.getInt("product_id")) })
                    }
                } else {
                    val rows = (api.get("/stock/expiry", mapOf("within" to 90, "search" to q, "per_page" to 200)) as JSONObject).optJSONArray("data").objects()
                    if (rows.isEmpty()) state.empty(R.drawable.ic_check, "Nothing expiring", "Batches expiring in the next 90 days show up here.") else state.hide()
                    rows.forEach { b ->
                        val prod = b.optJSONObject("product") ?: JSONObject()
                        val p = PosProduct.from(JSONObject().put("product_id", prod.optInt("id")).put("units", prod.optJSONArray("units")?.let { u ->
                            org.json.JSONArray().apply { u.objects().forEachIndexed { i, x -> put(JSONObject(x.toString()).put("id", i + 1)) } }
                        }))
                        val expired = b.optBoolean("expired")
                        content.addView(menuRow(R.drawable.ic_expiry, prod.optString("name"),
                            "${b.optStringOrNull("batch_no") ?: "—"} · ${if (expired) "EXPIRED" else "${b.optInt("days_left")} d"} · ${p.describe(b.optLong("qty_on_hand"))}" + (b.optStringOrNull("rack")?.let { " · $it" } ?: ""),
                            color = if (expired) R.color.danger else R.color.text) { tab = Tab.CHECK; renderTabs(); check(productId = prod.getInt("id")) })
                    }
                }
                busy(false)
            } catch (e: Exception) {
                busy(false)
                if (!handleAuth(e)) state.error(e) { loadList() }
            }
        }
    }
}
