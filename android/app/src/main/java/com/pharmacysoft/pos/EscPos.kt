package com.pharmacysoft.pos

import java.io.ByteArrayOutputStream
import java.text.Normalizer

/**
 * ESC/POS receipt encoder — a port of frontend/src/lib/escpos.ts, so receipts from a
 * phone match the web till's. **Change both when the layout changes** (CONVENTIONS.md).
 *
 * Printer-safety rules from mess_soft (tuned on real printers): printable ASCII only,
 * 3 characters kept off the right edge, tear-off feed when there is no cutter.
 */
object EscPos {
    data class Profile(val printWidthDots: Int, val columns: Int, val font: Char)

    private val PRINT_WIDTHS_80MM = listOf(64, 66, 68, 70, 72)

    /** Characters that fit in a print area, always leaving one dot spare. */
    fun columnsFor(widthDots: Int, font: Char) = (widthDots - 1) / (if (font == 'A') 12 else 9)

    /**
     * From the receipt settings. [builtIn58] = a Sunmi-style built-in 58mm printer, which
     * ignores the font command and always prints Font A.
     */
    fun profileFor(s: ReceiptSettings, builtIn58: Boolean = false): Profile {
        if (builtIn58) return Profile(384, columnsFor(384, 'A'), 'A')
        if (s.paperWidth == "80") {
            val mm = if (s.printWidthMm in PRINT_WIDTHS_80MM) s.printWidthMm else 64
            val dots = mm * 8
            val font = if (s.textSize == "compact") 'B' else 'A'
            return Profile(dots, columnsFor(dots, font), font)
        }
        return Profile(384, 42, 'B') // 58mm stays on Font B
    }

    fun receipt(data: ReceiptData, profile: Profile, reprint: Boolean = false, autoCut: Boolean = false): ByteArray {
        val s = data.settings
        val p = Buf(profile)
        val w = profile.columns - 3 // keep 3 characters off the right edge

        p.initialize(); p.font(profile.font); p.printWidth(profile.printWidthDots)

        p.heading(data.pharmacyName)
        p.align(1)
        (data.branchLines + s.headerLines.split(Regex("\\r?\\n"))).map { it.trim() }.filter { it.isNotEmpty() }
            .forEach { p.text(wrap(it, w).joinToString("\n") + "\n") }
        p.rule('=', w)
        if (data.voided) {
            p.bold(true); p.size(0x11); p.text("** VOID **\n"); p.size(0); p.text("Not valid as a receipt\n"); p.bold(false)
            p.rule('=', w)
        }

        p.align(0)
        p.text(twoColumns("Inv: ${data.number}", "${data.date} ${data.time}", w))
        p.text(twoColumns("By: ${data.cashier}", if (reprint) "DUPLICATE" else "", w))
        data.customer?.let { p.text(wrap("Customer: $it", w).joinToString("\n") + "\n") }
        data.patientName?.let { p.text("Patient: $it\n") }
        data.doctorName?.let { p.text("Doctor: $it\n") }
        p.rule('-', w)

        // Whole rupees when the bill is rounded; the rounding sits in the discount (BillFigures).
        val fig = data.figures
        // Item, then "qty unit x rate ... amount" on the next line: long medicine names stay whole.
        for (item in data.items) {
            p.bold(true); p.text(wrap(item.name, w).joinToString("\n") + "\n"); p.bold(false)
            val disc = if (item.discountPercent > 0) " -${trimNumber(item.discountPercent)}%" else ""
            p.text(twoColumns("  ${item.quantity} ${item.unit} x ${num(item.rate)}$disc", num(fig.round(item.amount)), w))
            if (s.showBatch && item.batch != null) p.text("  B: ${item.batch}\n")
        }
        p.rule('-', w)

        if (fig.discount > 0) {
            p.text(twoColumns("Gross", rs(fig.items), w)); p.text(twoColumns("Discount", "-" + rs(fig.discount), w))
            data.deals.forEach { (name, off) -> p.text(twoColumns("  $name".take(w - 12), "-" + rs(fig.round(off)), w)) }
            data.billDiscount?.let { (label, off) -> p.text(twoColumns("  $label", "-" + rs(fig.round(off)), w)) }
        }
        if (data.taxTotal > 0) p.text(twoColumns("Incl. sales tax", rs(data.taxTotal), w))

        val totalW = columnsFor(profile.printWidthDots, 'A') - 3
        val totalText = rs(data.total)
        p.font('A'); p.bold(true); p.size(0x01)
        p.text("TOTAL" + " ".repeat(maxOf(1, totalW - 5 - totalText.length)) + totalText + "\n")
        p.size(0); p.bold(false); p.font(profile.font)
        p.rule('=', w)

        for (pay in data.payments) p.text(twoColumns(pay.label + (pay.reference?.let { " ($it)" } ?: ""), rs(pay.amount), w))
        data.amountReceived?.let {
            p.text(twoColumns("Cash received", rs(it), w)); p.text(twoColumns("Change", rs(data.change), w))
        }
        data.fiscalInvoiceNo?.let { p.text("FBR Inv: $it\n") }

        p.feed(1); p.align(1); p.barcode128(data.number); p.text("\n")
        if (s.footerText.isNotBlank()) p.text(wrap(s.footerText.trim(), w).joinToString("\n") + "\n")
        p.align(0)

        if (autoCut) {
            p.feed(3); p.raw(0x1d, 0x56, 1)
        } else {
            p.feed(1); p.align(1); p.text("- - - - - -  TEAR HERE  - - - - - -\n"); p.feed(s.tearFeedLines.coerceIn(0, 10))
        }
        return p.bytes()
    }

    /** A short test slip for the printer set-up screen. */
    fun testPage(profile: Profile, printerName: String): ByteArray {
        val p = Buf(profile)
        val w = profile.columns - 3
        p.initialize(); p.font(profile.font); p.printWidth(profile.printWidthDots)
        p.heading("Test print")
        p.align(1); p.text("$printerName\n"); p.rule('-', w); p.align(0)
        p.text(twoColumns("Left", "Right", w))
        p.text("1234567890".repeat(10).take(w) + "\n")
        p.feed(1); p.align(1); p.barcode128("TEST-123"); p.text("\n")
        p.feed(1); p.text("- - - - - -  TEAR HERE  - - - - - -\n"); p.feed(3)
        return p.bytes()
    }

    /** A row of a printed summary: a section heading (right = null), a label + amount, or a rule ("-"). */
    data class SlipRow(val left: String, val right: String? = null, val bold: Boolean = false)

    /** A plain slip of label / amount rows (day-end summary). */
    fun slip(profile: Profile, heading: String, subheading: List<String>, rows: List<SlipRow>): ByteArray {
        val p = Buf(profile)
        val w = profile.columns - 3
        p.initialize(); p.font(profile.font); p.printWidth(profile.printWidthDots)
        p.heading(heading)
        p.align(1); subheading.forEach { p.text(it + "\n") }; p.rule('-', w); p.align(0)
        rows.forEach { r ->
            when {
                r.left == "-" -> p.rule('-', w)
                r.right == null -> { p.feed(1); p.bold(true); p.text(r.left + "\n"); p.bold(false) }
                r.right.isEmpty() -> { p.bold(r.bold); p.text(wrap(r.left, w).joinToString("\n") + "\n"); p.bold(false) } // a line of text (a note)
                else -> { p.bold(r.bold); p.text(twoColumns(r.left, r.right, w)); p.bold(false) }
            }
        }
        p.feed(1); p.align(1); p.text("- - - - - -  TEAR HERE  - - - - - -\n"); p.feed(3)
        return p.bytes()
    }

    private fun trimNumber(d: Double) = if (d % 1.0 == 0.0) d.toLong().toString() else d.toString()

    private fun num(paisa: Long) = rs(paisa).removePrefix("Rs.")

    private fun padLeft(s: String, width: Int) = if (s.length >= width) s else " ".repeat(width - s.length) + s

    /** Left and right on one line; if they don't fit, the right part goes on its own line — never truncated. */
    fun twoColumns(left: String, right: String, width: Int): String =
        if (left.length + right.length + 1 <= width) left + " ".repeat(width - left.length - right.length) + right + "\n"
        else left + "\n" + padLeft(right, width) + "\n"

    /** Word-wrap to [width]; never drops text. */
    fun wrap(str: String, width: Int): List<String> {
        val lines = mutableListOf<String>()
        var current = ""
        for (w0 in str.trim().split(Regex("\\s+"))) {
            var word = w0
            while (word.length > width) {
                if (current.isNotEmpty()) { lines += current; current = "" }
                lines += word.take(width)
                word = word.drop(width)
            }
            if (word.isEmpty()) continue
            current = when {
                current.isEmpty() -> word
                current.length + 1 + word.length <= width -> "$current $word"
                else -> { lines += current; word }
            }
        }
        if (current.isNotEmpty() || lines.isEmpty()) lines += current
        return lines
    }

    private val REPLACEMENTS = mapOf(
        '‘' to "'", '’' to "'", '“' to "\"", '”' to "\"", '–' to "-", '—' to "-", '•' to "*",
        '·' to ".", '×' to "x", '…' to "...", ' ' to " ", '₨' to "Rs",
    )

    /** Printable ASCII only: a byte >= 0x80 can swallow the next command on these printers. */
    fun ascii(str: String): String {
        val sb = StringBuilder()
        for (ch in Normalizer.normalize(str, Normalizer.Form.NFKD)) {
            when {
                ch.code in 0x20..0x7e || ch == '\n' -> sb.append(ch)
                Character.getType(ch) == Character.NON_SPACING_MARK.toInt() -> {}
                else -> sb.append(REPLACEMENTS[ch] ?: "?")
            }
        }
        return sb.toString()
    }

    private class Buf(private val profile: Profile) {
        private val out = ByteArrayOutputStream()

        fun raw(vararg b: Int) { b.forEach { out.write(it) } }
        fun text(s: String) { out.write(ascii(s).toByteArray(Charsets.US_ASCII)) }
        fun initialize() = raw(0x1b, 0x40, 0x1c, 0x2e) // ESC @, FS . (leave Chinese mode)
        fun font(f: Char) = raw(0x1b, 0x4d, if (f == 'A') 0 else 1)
        fun printWidth(dots: Int) = raw(0x1d, 0x57, dots and 0xff, (dots shr 8) and 0xff)
        fun align(m: Int) = raw(0x1b, 0x61, m)
        fun bold(on: Boolean) = raw(0x1b, 0x45, if (on) 1 else 0)
        /** GS ! n — 0x10 double width, 0x01 double height, 0x11 both, 0 normal. */
        fun size(n: Int) = raw(0x1d, 0x21, n)
        fun feed(n: Int) = raw(0x1b, 0x64, n)
        fun rule(ch: Char, width: Int) { bold(true); text(ch.toString().repeat(width) + "\n"); bold(false) }

        /** Big centred bold heading (Font A, double width when it fits), else wrapped body text. */
        fun heading(str: String) {
            val safeA = columnsFor(profile.printWidthDots, 'A') - 3
            align(1); bold(true)
            when {
                str.length * 2 <= safeA -> { font('A'); size(0x10); text(str + "\n"); size(0) }
                str.length <= safeA -> { font('A'); text(str + "\n") }
                else -> { font(profile.font); text(wrap(str, profile.columns - 3).joinToString("\n") + "\n") }
            }
            bold(false); font(profile.font)
        }

        /** CODE128 (subset B) with the text under it — a return starts by scanning the receipt. */
        fun barcode128(data: String) {
            val payload = ascii("{B$data").toByteArray(Charsets.US_ASCII)
            raw(0x1d, 0x68, 60) // height
            raw(0x1d, 0x77, 2) // module width
            raw(0x1d, 0x48, 2) // text below
            raw(0x1d, 0x6b, 73, payload.size); out.write(payload)
        }

        fun bytes(): ByteArray = out.toByteArray()
    }
}
