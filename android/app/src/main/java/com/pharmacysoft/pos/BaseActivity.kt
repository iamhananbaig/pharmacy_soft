package com.pharmacysoft.pos

import android.content.Intent
import android.content.res.ColorStateList
import android.os.Build
import android.text.InputFilter
import android.text.InputType
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.inputmethod.InputMethodManager
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.TextView
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import org.json.JSONObject

/** Shared across screens for the life of the app process. */
object AppState {
    /** From GET /settings/till. */
    var receiptSettings = ReceiptSettings()
    var paymentMethods: List<String> = listOf("cash")
    var maxDiscountPercent = 0
    var tillLoaded = false
}

/**
 * Every screen: edge-to-edge window with system-bar and keyboard insets, the app font,
 * the shared top bar, and dialogs (bottom sheets and pop-ups).
 */
abstract class ScreenActivity : ComponentActivity() {
    private var windowReady = false

    /**
     * On a tablet, the screen's content is kept to a centred column this wide (dp) so lists
     * and forms don't stretch across a landscape screen; 0 = the screen lays itself out.
     */
    protected open val tabletColumnDp = 880

    override fun onCreate(savedInstanceState: android.os.Bundle?) {
        // Tablets stand in landscape at the counter (either way up); phones stay portrait.
        requestedOrientation = screenOrientation(this)
        super.onCreate(savedInstanceState)
    }

    override fun onContentChanged() {
        super.onContentChanged()
        if (windowReady) return
        windowReady = true
        if (isTablet() && tabletColumnDp > 0) centreColumn()
        WindowCompat.setDecorFitsSystemWindows(window, false)
        if (Build.VERSION.SDK_INT < 27) window.navigationBarColor = getColor(R.color.ink) // no dark nav icons before 8.1
        val content = findViewById<ViewGroup>(android.R.id.content)
        content.setBackgroundColor(getColor(R.color.surface))
        ViewCompat.setOnApplyWindowInsetsListener(content) { v, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            val ime = insets.getInsets(WindowInsetsCompat.Type.ime())
            v.setPadding(bars.left, bars.top, bars.right, maxOf(bars.bottom, ime.bottom))
            WindowInsetsCompat.CONSUMED
        }
        Fonts.install(window.decorView)
    }

    /** Pads every part of the screen under the top bar so its content sits in the middle. */
    private fun centreColumn() {
        val root = findViewById<ViewGroup>(android.R.id.content).getChildAt(0) as? ViewGroup ?: return
        val side = (resources.displayMetrics.widthPixels - dp(tabletColumnDp)) / 2
        if (side <= 0) return
        for (i in 0 until root.childCount) {
            val v = root.getChildAt(i)
            if (v.id == R.id.topbar) continue
            v.setPaddingRelative(v.paddingStart + side, v.paddingTop, v.paddingEnd + side, v.paddingBottom)
            (v as? ViewGroup)?.clipToPadding = false
        }
    }

    // ── Top bar (view_topbar) ──

    protected fun topBar(title: String, back: Boolean = true) {
        findViewById<TextView>(R.id.title).text = title
        val backButton = findViewById<View>(R.id.back)
        if (back) backButton.setOnClickListener { onBackPressedDispatcher.onBackPressed() }
        else {
            backButton.visibility = View.GONE
            findViewById<View>(R.id.titleBox).setPadding(dp(14), 0, dp(8), 0)
        }
    }

    protected fun topSummary(text: CharSequence?) {
        findViewById<TextView>(R.id.summary).apply {
            this.text = text
            visibility = if (text.isNullOrEmpty()) View.GONE else View.VISIBLE
        }
    }

    protected fun addTopAction(icon: Int, description: String, onClick: () -> Unit): FrameLayout =
        topAction(icon, description, onClick).also { findViewById<LinearLayout>(R.id.actions).addView(it) }

    /** The thin loading line under the top bar, for refreshes over content already shown. */
    protected fun busy(on: Boolean) {
        findViewById<ProgressBar>(R.id.progress)?.visibility = if (on) View.VISIBLE else View.INVISIBLE
    }

    // ── Dialogs ──

    protected fun showError(title: String, message: String?) {
        Sheet(this, centered = true).title(title).message(message ?: "").apply { button("OK", ButtonKind.SECONDARY) }.show()
    }

    protected fun confirm(title: String, message: String, action: String, danger: Boolean = false, onConfirm: () -> Unit) {
        Sheet(this, centered = true).title(title).message(message).apply {
            buttonPair("Cancel", action, if (danger) ButtonKind.DANGER else ButtonKind.PRIMARY, onPrimary = onConfirm)
        }.show()
    }

    /** A pop-up with a spinner, for short waits that block the screen. */
    protected fun progressPopup(message: String): Pair<Sheet, TextView> {
        val sheet = Sheet(this, centered = true).cancelable(false)
        val label = text(message, 16f)
        sheet.body.addView(LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            addView(ProgressBar(context).apply { indeterminateTintList = ColorStateList.valueOf(getColor(R.color.primary)) }, lp(dp(32), dp(32)).apply { marginEnd = dp(16) })
            addView(label, lp(0, weight = 1f))
        })
        return sheet.show() to label
    }

    protected fun field(hint: String, inputType: Int = InputType.TYPE_CLASS_TEXT, maxLength: Int = 255) = EditText(this).apply {
        this.hint = hint
        textSize = 17f
        this.inputType = inputType
        isSingleLine = inputType and InputType.TYPE_TEXT_FLAG_MULTI_LINE == 0
        filters = arrayOf(InputFilter.LengthFilter(maxLength))
        setBackgroundResource(R.drawable.field)
        setPadding(dp(14), dp(12), dp(14), dp(12))
        minHeight = dp(52)
        layoutParams = lp()
    }

    protected fun label(value: String) = text(value, 14f, R.color.muted, bold = true).apply { setPadding(0, dp(14), 0, dp(6)) }

    /** Filter chip; selected chips are filled. */
    protected fun chip(label: String, selected: Boolean, onClick: () -> Unit): TextView = TextView(this).apply {
        text = label
        textSize = 15f
        gravity = Gravity.CENTER
        minHeight = dp(38)
        setPadding(dp(16), 0, dp(16), 0)
        setBackgroundResource(R.drawable.pill)
        isSelected = selected
        setTextColor(if (selected) getColor(R.color.surface) else getColor(R.color.text))
        setOnClickListener { onClick() }
        layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { marginEnd = dp(8) }
    }

    protected fun toast(msg: String) = Toast.makeText(this, msg, Toast.LENGTH_SHORT).show()

    protected fun hideKeyboard() {
        val imm = getSystemService(InputMethodManager::class.java)
        currentFocus?.let { imm.hideSoftInputFromWindow(it.windowToken, 0); it.clearFocus() }
    }
}

/**
 * Signed-in screens: session and API, what to do when the server says no (signed out,
 * device blocked, app too old), receipt printing, the printer and branch pickers, the ☰ menu
 * and app updates.
 */
abstract class BaseActivity : ScreenActivity() {
    protected lateinit var session: Session
    protected lateinit var api: Api
    protected val appVersion: String by lazy { Updater.installedVersion(this) }

    /** Call first in onCreate; false means there's no session (or branch) and the activity is closing. */
    protected fun requireSession(): Boolean {
        session = Session(this)
        if (!session.isSignedIn || session.branchId == 0) {
            goToLogin()
            return false
        }
        api = Api(session, appVersion)
        SunmiPrinter.bind(this)
        return true
    }

    /** Settings the till needs (payment methods, discount limit, receipt layout), once per app start. */
    protected suspend fun loadTill(force: Boolean = false) {
        if (AppState.tillLoaded && !force) return
        val till = api.get("/settings/till") as JSONObject
        val sales = till.optJSONObject("sales") ?: JSONObject()
        AppState.paymentMethods = sales.optJSONArray("payment_methods")?.let { a -> (0 until a.length()).map { a.getString(it) } } ?: listOf("cash")
        AppState.maxDiscountPercent = sales.optInt("max_discount_percent")
        AppState.receiptSettings = ReceiptSettings.from(till.optJSONObject("receipt") ?: JSONObject())
        AppState.tillLoaded = true
    }

    // ── Camera scanning ──

    /** Opens the camera; scans come back through [onCameraScan] (continuous) while it stays open. */
    protected fun openCamera(prompt: String) {
        ScanBus.target = javaClass.name
        startActivity(Intent(this, ScanActivity::class.java).putExtra(ScanActivity.EXTRA_CONTINUOUS, true).putExtra(ScanActivity.EXTRA_PROMPT, prompt))
    }

    /** Call once in onCreate. Only this screen's own camera scans arrive. */
    protected fun onCameraScan(handle: (String) -> Unit) {
        // Read the name here: inside launch {} `javaClass` would be the coroutine's class.
        val screen = javaClass.name
        lifecycleScope.launch { ScanBus.codes.collect { if (ScanBus.target == screen) handle(it) } }
    }

    // ── When the server says no ──

    /**
     * Handles the answers that end what the user was doing: signed out (401), device
     * blocked, app too old (426). True if handled; otherwise show [e] yourself.
     */
    protected fun handleAuth(e: Exception): Boolean {
        if (e !is ApiException) return false
        return when {
            e.status == 401 -> { session.signOut(); toast("Signed out. Please sign in again."); goToLogin(); true }
            e.code == "device_blocked" -> {
                session.signOut()
                Sheet(this, centered = true).title("Device blocked").message("An admin has blocked this phone. Ask them to unblock it on the web app's Devices page.")
                    .cancelable(false).apply { button("OK") { goToLogin() } }.show()
                true
            }
            e.status == 426 -> { showUpgradeRequired(e); true }
            else -> false
        }
    }

    private fun showUpgradeRequired(e: ApiException) {
        val body = e.body ?: JSONObject()
        val url = body.optStringOrNull("download_url")
        val sheet = Sheet(this, centered = true).title("Update needed").message(e.message ?: "This app is too old.").cancelable(false)
        if (url != null) {
            sheet.button("Update now") {
                downloadAndInstall(Updater.Release(body.optStringOrNull("latest_version") ?: body.optString("min_version"), "", url, 0,
                    body.optStringOrNull("sha256")?.lowercase(), body.optStringOrNull("min_version")))
            }
        } else {
            sheet.message("Ask an admin for the new version.")
        }
        sheet.button("Close", ButtonKind.SECONDARY) { finishAffinity() }
        sheet.show()
    }

    /** An error sheet, unless [handleAuth] took care of it. */
    protected fun fail(title: String, e: Exception) {
        if (handleAuth(e)) return
        showError(title, e.message)
    }

    // ── Receipt printing ──

    /**
     * Prints a sale's receipt, showing progress in a sheet with Retry / Close. Without a
     * printer set up, offers to set one up instead.
     */
    protected fun printReceipt(saleId: Int, reprint: Boolean, onDone: () -> Unit = {}) {
        if (Printers.current(this).kind == Printers.Kind.NONE) {
            Sheet(this, centered = true).title("No printer set up").message("Choose the printer this phone prints receipts on.").apply {
                buttonPair("Not now", "Choose printer", onSecondary = onDone) { choosePrinter() }
            }.show()
            return
        }
        val (popup, label) = progressPopup("Printing…")
        lifecycleScope.launch {
            try {
                val data = ReceiptData.from(api.get("/sales/$saleId/receipt") as JSONObject)
                label.text = "Printing ${data.number}…"
                Printers.print(this@BaseActivity, EscPos.receipt(data, Printers.profile(this@BaseActivity, data.settings), reprint, Printers.autoCut(this@BaseActivity)))
                popup.dismiss()
                toast("Printed ${data.number}")
                // A duplicate is noted in the activity log (best effort).
                if (reprint) runCatching { api.post("/sales/$saleId/reprint") }
                onDone()
            } catch (e: Exception) {
                popup.dismiss()
                if (handleAuth(e)) return@launch
                Sheet(this@BaseActivity, centered = true).title("Not printed").message(e.message ?: "Print failed").apply {
                    buttonPair("Close", "Retry", onSecondary = onDone) { printReceipt(saleId, reprint, onDone) }
                }.show()
            }
        }
    }

    /** Prints bytes made by [build] on the chosen printer, with progress and Retry. */
    protected fun printSlip(what: String, build: (EscPos.Profile) -> ByteArray) {
        if (Printers.current(this).kind == Printers.Kind.NONE) {
            Sheet(this, centered = true).title("No printer set up").message("Choose the printer this phone prints on.").apply {
                buttonPair("Not now", "Choose printer") { choosePrinter() }
            }.show()
            return
        }
        val (popup, _) = progressPopup("Printing $what…")
        lifecycleScope.launch {
            try {
                Printers.print(this@BaseActivity, build(Printers.profile(this@BaseActivity, AppState.receiptSettings)))
                popup.dismiss()
                toast("Printed")
            } catch (e: Exception) {
                popup.dismiss()
                Sheet(this@BaseActivity, centered = true).title("Not printed").message(e.message ?: "Print failed").apply {
                    buttonPair("Close", "Retry") { printSlip(what, build) }
                }.show()
            }
        }
    }

    private val askBluetooth = registerForActivityResult(androidx.activity.result.contract.ActivityResultContracts.RequestMultiplePermissions()) {
        if (!Printers.needsBluetoothPermission(this)) choosePrinter() else showError("Bluetooth not allowed", "Allow \"Nearby devices\" for Pharmacy POS in Android settings to print on a Bluetooth printer.")
    }

    private fun requestPrinterPermissions() {
        askBluetooth.launch(arrayOf(android.Manifest.permission.BLUETOOTH_CONNECT))
    }

    /** Built-in (Sunmi) printer, a paired Bluetooth printer, or none; with a test print. */
    protected fun choosePrinter() {
        if (Printers.needsBluetoothPermission(this) && !Build.MANUFACTURER.equals("SUNMI", true)) {
            requestPrinterPermissions()
            return
        }
        val current = Printers.current(this)
        val sheet = Sheet(this).title("Receipt printer", "Now: ${current.label}. Pair a Bluetooth printer in Android's Bluetooth settings first.")
        fun pick(choice: Printers.Choice) {
            Printers.save(this, choice)
            sheet.dismiss()
            if (choice.kind == Printers.Kind.NONE) { toast("Receipts won't print"); return }
            confirm("Print a test page?", "${choice.label} is now this phone's receipt printer.", "Test print") { testPrint() }
        }
        if (SunmiPrinter.isReady || Build.MANUFACTURER.equals("SUNMI", true)) {
            sheet.body.addView(menuRow(R.drawable.ic_print, "Built-in printer", if (current.kind == Printers.Kind.SUNMI) "In use" else null) { pick(Printers.Choice(Printers.Kind.SUNMI)) })
        }
        val paired = try { Printers.paired(this) } catch (e: Exception) { sheet.body.addView(text(e.message ?: "", 15f, R.color.danger)); emptyList() }
        paired.forEach { d ->
            val inUse = current.kind == Printers.Kind.BLUETOOTH && current.address == d.address
            sheet.body.addView(menuRow(R.drawable.ic_bluetooth, d.name, if (inUse) "In use" else d.address) {
                if (Printers.needsBluetoothPermission(this)) {
                    sheet.dismiss()
                    requestPrinterPermissions()
                } else pick(Printers.Choice(Printers.Kind.BLUETOOTH, d.address, d.name))
            })
        }
        if (Printers.needsBluetoothConnectPermission(this)) {
            sheet.body.addView(menuRow(R.drawable.ic_bluetooth, "Allow Bluetooth printers", null) {
                sheet.dismiss()
                requestPrinterPermissions()
            })
        }
        if (paired.isEmpty() && !SunmiPrinter.isReady) sheet.body.addView(text("No paired Bluetooth devices.", 15f, R.color.muted).apply { setPadding(0, dp(8), 0, dp(8)) })
        sheet.body.addView(android.widget.CheckBox(this).apply {
            text = "Printer has a paper cutter"
            textSize = 15f
            isChecked = Printers.autoCut(this@BaseActivity)
            setOnCheckedChangeListener { _, on -> Printers.setAutoCut(this@BaseActivity, on) }
            setPadding(dp(8), dp(12), 0, dp(12))
        })
        if (current.kind != Printers.Kind.NONE) sheet.button("Test print", ButtonKind.SECONDARY) { testPrint() }
        sheet.button("No printer", ButtonKind.DANGER_QUIET) { pick(Printers.Choice(Printers.Kind.NONE)) }
        sheet.show()
    }

    private fun testPrint() {
        val (popup, _) = progressPopup("Printing a test page…")
        lifecycleScope.launch {
            try {
                val choice = Printers.current(this@BaseActivity)
                Printers.print(this@BaseActivity, EscPos.testPage(Printers.profile(this@BaseActivity, AppState.receiptSettings), choice.label))
                popup.dismiss()
                toast("Test page printed")
            } catch (e: Exception) {
                popup.dismiss()
                showError("Not printed", e.message)
            }
        }
    }

    // ── Branch ──

    /** Pick the branch to work in (when the user has more than one and the phone isn't locked to one). */
    protected fun chooseBranch(onChosen: () -> Unit) {
        val branches = session.branches
        val sheet = Sheet(this).title("Branch", "Sales, stock and receipts are for this branch.")
        branches.forEach { b ->
            sheet.body.addView(menuRow(R.drawable.ic_package, b.name, if (b.id == session.branchId) "Current" else b.code) {
                sheet.dismiss()
                if (b.id != session.branchId) { session.branchId = b.id; AppState.tillLoaded = false; onChosen() }
            })
        }
        sheet.button("Cancel", ButtonKind.SECONDARY)
        sheet.show()
    }

    protected val canSwitchBranch: Boolean get() = session.lockedBranchId == 0 && session.branches.size > 1

    // ── ☰ More ──

    protected fun showMenu() {
        val sheet = Sheet(this).title(session.userName, listOfNotNull(session.branch?.name, "Version $appVersion").joinToString(" · "))
        fun row(icon: Int, label: String, detail: String? = null, go: () -> Unit) = sheet.body.addView(menuRow(icon, label, detail) { sheet.dismiss(); go() })
        if (this !is PosActivity && session.can("sales:create")) row(R.drawable.ic_receipt_long, "POS") { open(PosActivity::class.java) }
        if (this !is SalesActivity && (session.can("sales:create") || session.can("sales:view") || session.can("sales:return"))) row(R.drawable.ic_receipt_long, "Today's sales") { open(SalesActivity::class.java) }
        if (this !is StockActivity && (session.can("products:view") || session.can("stock:view"))) row(R.drawable.ic_search, "Price & stock check") { open(StockActivity::class.java) }
        if (this !is ReceivingActivity && session.can("purchases:view")) row(R.drawable.ic_package, "Receive goods") { open(ReceivingActivity::class.java) }
        if (this !is OrdersActivity && session.can("purchases:view")) row(R.drawable.ic_receipt_long, "Purchase orders") { open(OrdersActivity::class.java) }
        if (this !is OpeningStockActivity && session.can("stock:opening-import")) row(R.drawable.ic_barcode, "Opening stock") { open(OpeningStockActivity::class.java) }
        if (this !is DashboardActivity && session.can("reports:view")) row(R.drawable.ic_bar_chart, "Dashboard") { open(DashboardActivity::class.java) }
        if (this !is DayEndActivity && (session.can("reports:view") || session.can("cash:close"))) row(R.drawable.ic_calendar_today, "Day end") { open(DayEndActivity::class.java) }
        if (this !is VoidsActivity && listOf("sales:void-approve", "sales:return-approve", "sales:create", "sales:return").any { session.can(it) }) {
            row(R.drawable.ic_block, "Void & return requests") { open(VoidsActivity::class.java) }
        }
        if (this !is DiscountApprovalsActivity && session.can("sales:discount-override")) row(R.drawable.ic_check_circle, "Discount approvals") { open(DiscountApprovalsActivity::class.java) }
        if (session.lastSaleId > 0 && session.can("sales:create")) row(R.drawable.ic_print, "Reprint last receipt") { printReceipt(session.lastSaleId, reprint = true) }
        row(R.drawable.ic_print, "Printer", Printers.current(this).label) { choosePrinter() }
        if (canSwitchBranch) row(R.drawable.ic_package, "Switch branch", session.branch?.code) { chooseBranch { recreateAll() } }
        row(R.drawable.ic_system_update, "Check for updates") { checkForUpdates(manual = true) }
        row(R.drawable.ic_logout, "Sign out") {
            confirm("Sign out?", "The next person signs in with their own account.", "Sign out") {
                lifecycleScope.launch { api.logout(); goToLogin() }
            }
        }
        sheet.show()
    }

    private fun open(cls: Class<*>) {
        startActivity(Intent(this, cls).addFlags(Intent.FLAG_ACTIVITY_REORDER_TO_FRONT))
        if (this !is PosActivity) finish()
    }

    /** After a branch switch: back to a fresh POS. */
    private fun recreateAll() {
        startActivity(Intent(this, if (session.can("sales:create")) PosActivity::class.java else StockActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_CLEAR_TASK or Intent.FLAG_ACTIVITY_NEW_TASK))
        finish()
    }

    // ── App updates ──

    /** Automatic checks (at most every 6 hours) stay silent unless there is an update; a manual check always answers. */
    protected fun checkForUpdates(manual: Boolean) {
        val now = System.currentTimeMillis()
        if (!manual && now - session.lastUpdateCheck < 6 * 60 * 60 * 1000L) return
        val progress = if (manual) progressPopup("Checking for updates…").first else null
        lifecycleScope.launch {
            try {
                val latest = Updater.latest(session.server)
                session.lastUpdateCheck = now
                progress?.dismiss()
                if (latest != null && Updater.isNewer(latest.version, appVersion)) offerUpdate(latest)
                else if (manual) showError("You're up to date", "Version $appVersion is the latest.")
            } catch (e: Exception) {
                progress?.dismiss()
                if (manual) showError("Couldn't check for updates", "${e.message ?: "No connection"}\n\nInstalled version: $appVersion")
            }
        }
    }

    private fun offerUpdate(release: Updater.Release) {
        val sheet = Sheet(this).title("Version ${release.version} is available", "You have $appVersion")
        if (release.notes.isNotEmpty()) sheet.message(release.notes.take(1500))
        sheet.button("Update now") { downloadAndInstall(release) }
        sheet.button("Later", ButtonKind.SECONDARY)
        sheet.show()
    }

    private fun downloadAndInstall(release: Updater.Release) {
        val (popup, label) = progressPopup("Downloading ${release.version}… 0%")
        lifecycleScope.launch {
            try {
                val apk = Updater.download(this@BaseActivity, release) { percent -> label.text = "Downloading ${release.version}… $percent%" }
                popup.dismiss()
                Updater.install(this@BaseActivity, apk)
            } catch (e: Exception) {
                popup.dismiss()
                Sheet(this@BaseActivity, centered = true).title("Update failed").message(e.message ?: "Download failed").apply {
                    buttonPair("Close", "Retry") { downloadAndInstall(release) }
                }.show()
            }
        }
    }

    protected fun goToLogin() {
        startActivity(Intent(this, LoginActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_CLEAR_TASK or Intent.FLAG_ACTIVITY_NEW_TASK))
        finish()
    }
}
