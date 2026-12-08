package com.pharmacysoft.pos

import android.Manifest
import android.annotation.SuppressLint
import android.bluetooth.BluetoothManager
import android.bluetooth.BluetoothSocket
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import java.io.IOException
import java.util.UUID

/**
 * Where receipts go: the built-in printer of a Sunmi handheld, or a paired Bluetooth
 * thermal printer (ESC/POS over the serial profile). Chosen once per phone (☰ → Printer).
 */
object Printers {
    data class Choice(val kind: Kind, val address: String = "", val name: String = "") {
        val label: String get() = when (kind) {
            Kind.NONE -> "No printer"
            Kind.SUNMI -> "Built-in printer"
            Kind.BLUETOOTH -> name.ifEmpty { address }
        }
    }

    enum class Kind { NONE, SUNMI, BLUETOOTH }

    data class Paired(val address: String, val name: String)

    private val SPP: UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB")

    fun current(context: Context): Choice {
        val p = prefs(context)
        val kind = runCatching { Kind.valueOf(p.getString("kind", null) ?: "") }.getOrNull()
            ?: if (SunmiPrinter.isReady || Build.MANUFACTURER.equals("SUNMI", ignoreCase = true)) Kind.SUNMI else Kind.NONE
        return Choice(kind, p.getString("address", "") ?: "", p.getString("name", "") ?: "")
    }

    fun save(context: Context, choice: Choice) {
        prefs(context).edit().putString("kind", choice.kind.name).putString("address", choice.address).putString("name", choice.name).apply()
    }

    /** Printer with a cutter: cut instead of the tear-off feed. */
    fun autoCut(context: Context) = prefs(context).getBoolean("auto_cut", false)

    fun setAutoCut(context: Context, on: Boolean) = prefs(context).edit().putBoolean("auto_cut", on).apply()

    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences("printer", Context.MODE_PRIVATE)

    fun needsBluetoothConnectPermission(context: Context) =
        Build.VERSION.SDK_INT >= 31 && context.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) != PackageManager.PERMISSION_GRANTED

    fun needsBluetoothPermission(context: Context) = needsBluetoothConnectPermission(context)

    /** Printers paired in Android's Bluetooth settings (printer-looking ones first). */
    @SuppressLint("MissingPermission")
    fun paired(context: Context): List<Paired> {
        if (needsBluetoothConnectPermission(context)) return emptyList()
        val adapter = context.getSystemService(BluetoothManager::class.java)?.adapter ?: return emptyList()
        if (!adapter.isEnabled) throw PrinterException("Bluetooth is off. Turn it on, then try again.")
        return adapter.bondedDevices.orEmpty().map { Paired(it.address, it.name ?: it.address) }
            .sortedWith(compareByDescending<Paired> { it.name.contains("print", true) || it.name.contains("pos", true) || it.name.contains("BT", false) }.thenBy { it.name })
    }

    fun profile(context: Context, settings: ReceiptSettings) =
        EscPos.profileFor(settings, builtIn58 = current(context).kind == Kind.SUNMI)

    /** Prints raw ESC/POS on the chosen printer. */
    suspend fun print(context: Context, data: ByteArray) {
        val choice = current(context)
        when (choice.kind) {
            Kind.NONE -> throw PrinterException("No printer set up. Choose one in ☰ → Printer.")
            Kind.SUNMI -> SunmiPrinter.print(context, data)
            Kind.BLUETOOTH -> bluetooth(context, choice.address, data)
        }
    }

    @SuppressLint("MissingPermission")
    private suspend fun bluetooth(context: Context, address: String, data: ByteArray) = withContext(Dispatchers.IO) {
        if (needsBluetoothPermission(context)) throw PrinterException("Allow Bluetooth for this app (☰ → Printer).")
        val adapter = context.getSystemService(BluetoothManager::class.java)?.adapter ?: throw PrinterException("This phone has no Bluetooth.")
        if (!adapter.isEnabled) throw PrinterException("Bluetooth is off. Turn it on and print again.")
        val device = runCatching { adapter.getRemoteDevice(address) }.getOrNull() ?: throw PrinterException("Printer not found. Choose it again in ☰ → Printer.")
        // A running scan slows the connection down; this app never scans, and on Android 12+
        // stopping someone else's scan needs the scan permission we don't ask for.
        runCatching { adapter.cancelDiscovery() }
        var socket: BluetoothSocket? = null
        try {
            socket = device.createRfcommSocketToServiceRecord(SPP)
            try {
                socket.connect()
            } catch (e: IOException) {
                // Some cheap printers only accept the insecure channel.
                runCatching { socket.close() }
                socket = device.createInsecureRfcommSocketToServiceRecord(SPP)
                socket.connect()
            }
            val out = socket.outputStream
            // Small chunks: cheap printers have small buffers and drop data sent too fast.
            data.toList().chunked(512).forEach { chunk ->
                out.write(chunk.toByteArray())
                out.flush()
                delay(20)
            }
            delay(400) // let the last bytes leave before closing
        } catch (e: IOException) {
            throw PrinterException("Couldn't reach the printer. Is it on and in range?")
        } finally {
            runCatching { socket?.close() }
        }
    }
}
