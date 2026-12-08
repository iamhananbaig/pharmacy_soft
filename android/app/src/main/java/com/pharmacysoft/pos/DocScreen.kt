package com.pharmacysoft.pos

import android.os.Handler
import android.os.Looper
import android.text.Editable
import android.text.TextWatcher
import android.view.KeyEvent
import android.view.View
import android.view.inputmethod.EditorInfo
import android.widget.Button
import android.widget.EditText
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import androidx.activity.OnBackPressedCallback
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONObject

/**
 * A document filled by scanning (layout activity_doc): header, scan / search box with the
 * camera and a hand-held scanner, the lines, and a footer with the total and the main
 * button. Subclasses load the document and handle a scanned [onCode] or a picked product.
 */
abstract class ScanDocActivity : InventoryActivity() {
    protected lateinit var content: LinearLayout
    protected lateinit var state: StateView
    protected lateinit var search: EditText
    protected lateinit var footerButton: Button
    private lateinit var resultsScroll: ScrollView
    private lateinit var results: LinearLayout
    private lateinit var message: TextView
    private var searchJob: Job? = null
    private val scanner = HardwareScanReceiver { onCode(it, fromCamera = false) }
    private val handler = Handler(Looper.getMainLooper())

    /** False: the camera closes after each code (when every scan needs typing, e.g. a count). */
    protected open val continuousCamera = true
    private val scanOne = registerForActivityResult(androidx.activity.result.contract.ActivityResultContracts.StartActivityForResult()) { r ->
        r.data?.getStringExtra(ScanActivity.EXTRA_CODE)?.let { onCode(it, fromCamera = false) }
    }

    /** A barcode / GS1 code from the camera, a hand-held scanner or typed. */
    protected abstract fun onCode(code: String, fromCamera: Boolean)

    /** A product picked from the search results. */
    protected abstract fun onProduct(product: JSONObject)

    protected fun setUpDoc(title: String) {
        setContentView(R.layout.activity_doc)
        topBar(title, back = true)
        content = findViewById(R.id.content)
        state = StateView(window.decorView)
        search = findViewById(R.id.search)
        footerButton = findViewById(R.id.footerButton)
        resultsScroll = findViewById(R.id.resultsScroll)
        results = findViewById(R.id.results)
        message = findViewById(R.id.message)
        message.setOnClickListener { message.visibility = View.GONE }

        findViewById<View>(R.id.camera).setOnClickListener {
            if (continuousCamera) openCamera("Scan each pack — the camera stays open")
            else scanOne.launch(android.content.Intent(this, ScanActivity::class.java).putExtra(ScanActivity.EXTRA_CONTINUOUS, false))
        }
        onCameraScan { onCode(it, fromCamera = true) }
        search.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) = scheduleSearch(s.toString().trim())
        })
        search.setOnEditorActionListener { _, actionId, event ->
            val enter = actionId == EditorInfo.IME_ACTION_SEARCH || actionId == EditorInfo.IME_ACTION_DONE ||
                (event?.keyCode == KeyEvent.KEYCODE_ENTER && event.action == KeyEvent.ACTION_DOWN)
            if (enter) submitSearch()
            enter
        }
        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (resultsScroll.visibility == View.VISIBLE) { search.setText(""); hideKeyboard(); return }
                isEnabled = false
                onBackPressedDispatcher.onBackPressed()
            }
        })
    }

    override fun onResume() { super.onResume(); if (::search.isInitialized) scanner.register(this) }
    override fun onPause() { super.onPause(); scanner.unregister(this) }

    /** Header line under the top bar; [onEdit] null = read only. */
    protected fun header(title: String, detail: String?, onEdit: (() -> Unit)?) {
        findViewById<TextView>(R.id.headerTitle).text = title
        findViewById<TextView>(R.id.headerDetail).apply { text = detail; visibility = if (detail.isNullOrEmpty()) View.GONE else View.VISIBLE }
        findViewById<ImageView>(R.id.headerEdit).visibility = if (onEdit == null) View.GONE else View.VISIBLE
        findViewById<View>(R.id.header).apply {
            isClickable = onEdit != null
            setOnClickListener(if (onEdit == null) null else View.OnClickListener { onEdit() })
        }
    }

    protected fun showScanBox(on: Boolean) {
        findViewById<View>(R.id.searchRow).visibility = if (on) View.VISIBLE else View.GONE
        if (!on) clearSearch()
    }

    protected fun footer(note: String, total: String, button: String?, kind: ButtonKind = ButtonKind.PRIMARY, onClick: () -> Unit = {}) {
        findViewById<TextView>(R.id.footerNote).text = note
        findViewById<TextView>(R.id.footerTotal).text = total
        footerButton.visibility = if (button == null) View.GONE else View.VISIBLE
        footerButton.text = button
        footerButton.setBackgroundResource(if (kind == ButtonKind.DANGER) R.drawable.btn_danger else R.drawable.btn_primary)
        footerButton.setOnClickListener { onClick() }
    }

    /** A message over the footer; it goes away by itself unless it is an error. */
    protected fun showMessage(text: String?, error: Boolean = true) {
        if (text.isNullOrEmpty()) { message.visibility = View.GONE; return }
        message.text = text
        message.setTextColor(getColor(if (error) R.color.danger else R.color.success))
        message.setBackgroundColor(getColor(if (error) R.color.danger_soft else R.color.success_soft))
        message.visibility = View.VISIBLE
        handler.removeCallbacksAndMessages(null)
        if (!error) handler.postDelayed({ message.visibility = View.GONE }, 2500)
    }

    protected fun clearSearch() {
        searchJob?.cancel()
        if (search.text.isNotEmpty()) search.setText("")
        resultsScroll.visibility = View.GONE
    }

    private fun submitSearch() {
        val q = search.text.toString().trim()
        if (q.isEmpty()) return
        if (looksLikeCode(q)) { clearSearch(); onCode(q, fromCamera = false); return }
        lifecycleScope.launch {
            try {
                val first = fetch(q).firstOrNull() ?: return@launch showMessage("No product matches “$q”.")
                clearSearch(); hideKeyboard(); onProduct(first)
            } catch (e: Exception) {
                if (!handleAuth(e)) showMessage(e.message)
            }
        }
    }

    private suspend fun fetch(q: String) =
        (api.get("/products", mapOf("search" to q, "status" to "active", "per_page" to 15)) as JSONObject).optJSONArray("data").objects()

    private fun scheduleSearch(q: String) {
        searchJob?.cancel()
        if (q.length < 2 || looksLikeCode(q)) { resultsScroll.visibility = View.GONE; return }
        searchJob = lifecycleScope.launch {
            delay(250)
            try {
                val rows = fetch(q)
                results.removeAllViews()
                if (rows.isEmpty()) results.addView(text("No product matches “$q”.", 15f, R.color.muted).apply { setPadding(dp(4), dp(12), 0, 0) })
                rows.forEach { p ->
                    val packs = Packs.of(p)
                    results.addView(listCard(p.optStringOrNull("display_name") ?: p.optString("name"),
                        listOf(listOfNotNull(p.optStringOrNull("code"), p.optJSONObject("manufacturer")?.optStringOrNull("name"), packs.all.joinToString(" / ") { it.name }).joinToString(" · ")),
                    ) { clearSearch(); hideKeyboard(); onProduct(p) })
                }
                resultsScroll.visibility = View.VISIBLE
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                if (!handleAuth(e)) showMessage(e.message)
            }
        }
    }
}
