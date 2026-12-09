package com.pharmacysoft.pos

import android.Manifest
import android.annotation.SuppressLint
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.content.res.ColorStateList
import android.graphics.Color
import android.media.AudioManager
import android.media.ToneGenerator
import android.os.Build
import android.os.Bundle
import android.os.VibrationEffect
import android.os.Vibrator
import android.view.Gravity
import android.view.View
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.TextView
import androidx.activity.ComponentActivity
import androidx.activity.result.contract.ActivityResultContracts
import androidx.camera.core.CameraSelector
import androidx.camera.core.ImageAnalysis
import androidx.camera.core.Preview
import androidx.camera.lifecycle.ProcessCameraProvider
import androidx.camera.view.PreviewView
import androidx.core.content.ContextCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.lifecycle.lifecycleScope
import com.google.mlkit.vision.barcode.BarcodeScannerOptions
import com.google.mlkit.vision.barcode.BarcodeScanning
import com.google.mlkit.vision.barcode.common.Barcode
import com.google.mlkit.vision.common.InputImage
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.launch
import java.util.concurrent.Executors

/**
 * Scans hand-offs between the camera screen and the screen that asked for it. The
 * camera stays open for the next pack ([ScanActivity.EXTRA_CONTINUOUS]); each code goes
 * out on [codes], and the screen that handles it answers on [feedback] ("Added Calpol").
 */
object ScanBus {
    /** The screen that opened the camera; only it handles the codes (others stay in the back stack). */
    @Volatile var target: String? = null
    private val _codes = MutableSharedFlow<String>(extraBufferCapacity = 8)
    val codes: SharedFlow<String> = _codes
    private val _feedback = MutableSharedFlow<Pair<Boolean, String>>(extraBufferCapacity = 8)
    val feedback: SharedFlow<Pair<Boolean, String>> = _feedback

    fun emit(code: String) = _codes.tryEmit(code)
    fun reply(ok: Boolean, message: String) = _feedback.tryEmit(ok to message)
}

/**
 * Full-screen camera reading EAN/UPC, Code 128 (our receipts), QR and GS1 DataMatrix with
 * ML Kit (model in the app, works without Google Play). GS1 codes are passed on raw, with
 * the GS separators, exactly as a 2D scanner sends them — the server parses them.
 */
class ScanActivity : ComponentActivity() {
    private lateinit var preview: PreviewView
    private lateinit var status: TextView
    private lateinit var torchButton: ImageView
    private var camera: androidx.camera.core.Camera? = null
    private var torchOn = false
    private var continuous = true
    /** Codes read since the first one of this pack, with how often (see [found]). */
    private class Seen(val format: Int, var count: Int = 0)
    private val votes = LinkedHashMap<String, Seen>()
    private val giveUp = Runnable { decide(timedOut = true) }
    /** Reads before this time belong to the pack just taken; each read pushes it on. */
    private var quietUntil = 0L
    private val handler = android.os.Handler(android.os.Looper.getMainLooper())
    private val analyzer = Executors.newSingleThreadExecutor()
    private val tone by lazy { runCatching { ToneGenerator(AudioManager.STREAM_NOTIFICATION, 80) }.getOrNull() }

    private val askCamera = registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        if (granted) startCamera() else { status.text = "Camera permission was refused. Allow it in Settings → Apps → Pharmacy POS."; }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        requestedOrientation = screenOrientation(this)
        continuous = intent.getBooleanExtra(EXTRA_CONTINUOUS, true)
        WindowCompat.setDecorFitsSystemWindows(window, false)

        preview = PreviewView(this).apply { scaleType = PreviewView.ScaleType.FILL_CENTER }
        val guide = View(this).apply { setBackgroundResource(R.drawable.scan_guide) }
        status = TextView(this).apply {
            setTextColor(Color.WHITE); textSize = 16f; gravity = Gravity.CENTER
            text = intent.getStringExtra(EXTRA_PROMPT) ?: "Point the camera at the barcode"
            setShadowLayer(6f, 0f, 0f, Color.BLACK)
        }
        val close = ImageView(this).apply {
            setImageResource(R.drawable.ic_close); imageTintList = ColorStateList.valueOf(Color.WHITE)
            scaleType = ImageView.ScaleType.CENTER; setBackgroundResource(R.drawable.ripple_round); contentDescription = "Close"
            setOnClickListener { finish() }
        }
        torchButton = ImageView(this).apply {
            setImageResource(R.drawable.ic_flashlight); imageTintList = ColorStateList.valueOf(Color.WHITE)
            scaleType = ImageView.ScaleType.CENTER; setBackgroundResource(R.drawable.ripple_round); contentDescription = "Torch"
            visibility = View.GONE
            setOnClickListener { torchOn = !torchOn; camera?.cameraControl?.enableTorch(torchOn); imageTintList = ColorStateList.valueOf(if (torchOn) Color.YELLOW else Color.WHITE) }
        }
        val done = TextView(this).apply {
            text = if (continuous) "Done" else "Cancel"; textSize = 17f; setTextColor(Color.WHITE); gravity = Gravity.CENTER
            setBackgroundResource(R.drawable.btn_scan_done); setOnClickListener { finish() }
        }

        val root = FrameLayout(this).apply {
            setBackgroundColor(Color.BLACK)
            addView(preview, FrameLayout.LayoutParams(-1, -1))
            addView(guide, FrameLayout.LayoutParams(dp(280), dp(180), Gravity.CENTER))
            addView(LinearLayout(context).apply {
                orientation = LinearLayout.HORIZONTAL
                addView(close, LinearLayout.LayoutParams(dp(52), dp(52)))
                addView(View(context), LinearLayout.LayoutParams(0, 1, 1f))
                addView(torchButton, LinearLayout.LayoutParams(dp(52), dp(52)))
            }, FrameLayout.LayoutParams(-1, -2, Gravity.TOP).apply { setMargins(dp(8), dp(8), dp(8), 0) })
            addView(LinearLayout(context).apply {
                orientation = LinearLayout.VERTICAL
                addView(status, LinearLayout.LayoutParams(-1, -2).apply { bottomMargin = dp(16) })
                addView(done, LinearLayout.LayoutParams(-1, dp(54)))
            }, FrameLayout.LayoutParams(-1, -2, Gravity.BOTTOM).apply { setMargins(dp(20), 0, dp(20), dp(20)) })
        }
        setContentView(root)
        ViewCompat.setOnApplyWindowInsetsListener(root) { v, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars())
            v.setPadding(bars.left, bars.top, bars.right, bars.bottom)
            WindowInsetsCompat.CONSUMED
        }

        lifecycleScope.launch {
            ScanBus.feedback.collect { (ok, message) ->
                status.text = message
                status.setTextColor(if (ok) Color.WHITE else Color.rgb(255, 160, 150))
            }
        }

        if (checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) startCamera()
        else askCamera.launch(Manifest.permission.CAMERA)
    }

    @SuppressLint("UnsafeOptInUsageError")
    private fun startCamera() {
        val scanner = BarcodeScanning.getClient(BarcodeScannerOptions.Builder().setBarcodeFormats(
            Barcode.FORMAT_EAN_13, Barcode.FORMAT_EAN_8, Barcode.FORMAT_UPC_A, Barcode.FORMAT_UPC_E,
            Barcode.FORMAT_CODE_128, Barcode.FORMAT_DATA_MATRIX, Barcode.FORMAT_QR_CODE,
        ).build())
        val future = ProcessCameraProvider.getInstance(this)
        future.addListener({
            val provider = future.get()
            val previewUse = Preview.Builder().build().also { it.surfaceProvider = preview.surfaceProvider }
            val analysis = ImageAnalysis.Builder().setBackpressureStrategy(ImageAnalysis.STRATEGY_KEEP_ONLY_LATEST).build()
            analysis.setAnalyzer(analyzer) { proxy ->
                val media = proxy.image
                if (media == null) { proxy.close(); return@setAnalyzer }
                scanner.process(InputImage.fromMediaImage(media, proxy.imageInfo.rotationDegrees))
                    .addOnSuccessListener { codes ->
                        val reads = codes.mapNotNull { c -> c.rawValue?.takeIf { it.isNotEmpty() }?.let { it to c.format } }
                        if (reads.isNotEmpty()) runOnUiThread { reads.forEach { (raw, format) -> found(raw, format) } }
                    }
                    .addOnCompleteListener { proxy.close() }
            }
            try {
                provider.unbindAll()
                camera = provider.bindToLifecycle(this, CameraSelector.DEFAULT_BACK_CAMERA, previewUse, analysis)
                if (camera?.cameraInfo?.hasFlashUnit() == true) torchButton.visibility = View.VISIBLE
            } catch (e: Exception) {
                status.text = "The camera could not be started."
            }
        }, ContextCompat.getMainExecutor(this))
    }

    /**
     * The camera sometimes misreads part of a barcode as another valid code (e.g. a UPC or
     * EAN-8 inside an EAN-13) and can flip between the two. So a code is only taken once it
     * has been read [CONFIRM] times and at least twice as often as anything else. If nothing
     * wins within [MAX_WAIT_MS], the stronger kind of barcode wins (2D, then EAN-13, then the
     * short ones), and a code read only once is dropped. After a code is taken, every read
     * is ignored until nothing has been seen for [QUIET_MS], i.e. the pack has left the frame.
     */
    private fun found(raw: String, format: Int) {
        val now = System.currentTimeMillis()
        if (now < quietUntil) { quietUntil = now + QUIET_MS; return }
        if (votes.isEmpty()) handler.postDelayed(giveUp, MAX_WAIT_MS)
        votes.getOrPut(raw) { Seen(format) }.count++
        val ranked = ranked()
        val top = ranked.first().value.count
        val next = ranked.getOrNull(1)?.value?.count ?: 0
        if (top >= CONFIRM && top >= 2 * next) decide(timedOut = false)
    }

    private fun ranked() = votes.entries.sortedWith(
        compareByDescending<Map.Entry<String, Seen>> { it.value.count }
            .thenByDescending { strength(it.value.format) }
            .thenByDescending { it.key.length },
    )

    private fun strength(format: Int) = when (format) {
        Barcode.FORMAT_DATA_MATRIX, Barcode.FORMAT_QR_CODE, Barcode.FORMAT_CODE_128 -> 3
        Barcode.FORMAT_EAN_13 -> 2
        Barcode.FORMAT_UPC_A -> 1
        else -> 0 // EAN-8, UPC-E: short, the usual misreads
    }

    private fun decide(timedOut: Boolean) {
        handler.removeCallbacks(giveUp)
        val ranked = ranked()
        votes.clear()
        // Timed out: the strongest kind of code read more than once (a lone read is too unsure).
        val pick = if (!timedOut) ranked.firstOrNull() else ranked.filter { it.value.count >= 2 }
            .sortedWith(compareByDescending<Map.Entry<String, Seen>> { strength(it.value.format) }.thenByDescending { it.value.count })
            .firstOrNull()
        val raw = pick?.key ?: return
        android.util.Log.d("ScanActivity", "took $raw (${pick.value.count} reads) from ${ranked.joinToString { "${it.key}×${it.value.count}" }}")
        quietUntil = System.currentTimeMillis() + QUIET_MS
        if (isFinishing) return
        beep()
        if (continuous) {
            status.text = "Looking up…"
            ScanBus.emit(raw)
        } else {
            setResult(RESULT_OK, Intent().putExtra(EXTRA_CODE, raw))
            finish()
        }
    }

    private fun beep() {
        tone?.startTone(ToneGenerator.TONE_PROP_BEEP, 80)
        val v = getSystemService(Vibrator::class.java) ?: return
        if (Build.VERSION.SDK_INT >= 26) v.vibrate(VibrationEffect.createOneShot(40, VibrationEffect.DEFAULT_AMPLITUDE)) else @Suppress("DEPRECATION") v.vibrate(40)
    }

    override fun onDestroy() {
        super.onDestroy()
        handler.removeCallbacksAndMessages(null)
        analyzer.shutdown()
        tone?.release()
    }

    companion object {
        const val EXTRA_CONTINUOUS = "continuous"
        const val EXTRA_PROMPT = "prompt"
        const val EXTRA_CODE = "code"
        private const val CONFIRM = 3
        private const val MAX_WAIT_MS = 1200L
        private const val QUIET_MS = 1500L
    }
}

/**
 * Handhelds with a built-in scanner set to "broadcast" output (Sunmi, Urovo and most
 * Chinese PDAs) send scans as intents rather than keystrokes. Keyboard-mode scanners
 * need nothing: they type into the focused search box and press Enter.
 */
class HardwareScanReceiver(private val onScan: (String) -> Unit) : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val code = KEYS.firstNotNullOfOrNull { intent.getStringExtra(it) }?.trim()
        if (!code.isNullOrEmpty()) onScan(code)
    }

    fun register(context: Context) {
        val filter = IntentFilter().apply { ACTIONS.forEach { addAction(it) } }
        if (Build.VERSION.SDK_INT >= 33) context.registerReceiver(this, filter, Context.RECEIVER_EXPORTED) else context.registerReceiver(this, filter)
    }

    fun unregister(context: Context) = runCatching { context.unregisterReceiver(this) }

    companion object {
        private val ACTIONS = listOf(
            "com.sunmi.scanner.ACTION_DATA_CODE_RECEIVED", // Sunmi
            "android.intent.ACTION_DECODE_DATA", // Urovo
            "com.android.server.scannerservice.broadcast", // many generic PDAs
            "nlscan.action.SCANNER_RESULT", // Newland
        )
        private val KEYS = listOf("data", "barcode_string", "scannerdata", "SCAN_BARCODE1")
    }
}
