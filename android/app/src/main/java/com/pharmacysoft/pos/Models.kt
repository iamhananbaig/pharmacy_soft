package com.pharmacysoft.pos

import org.json.JSONArray
import org.json.JSONObject
import java.util.Locale
import kotlin.math.abs

// Money is integer paisa everywhere (API.md); quantities of stock are base units.

fun JSONArray?.objects(): List<JSONObject> =
    if (this == null) emptyList() else (0 until length()).map { getJSONObject(it) }

fun JSONObject.optStringOrNull(key: String): String? =
    if (isNull(key)) null else optString(key).takeIf { it.isNotEmpty() }

fun JSONObject.optIntOrNull(key: String): Int? = if (!has(key) || isNull(key)) null else optInt(key)

fun JSONObject.optLongOrNull(key: String): Long? = if (!has(key) || isNull(key)) null else optLong(key)

/** Rs.1,250 or Rs.12.50 — whole rupees without decimals, as on the web. */
fun rs(paisa: Long): String {
    val sign = if (paisa < 0) "-" else ""
    val p = abs(paisa)
    return if (p % 100 == 0L) "${sign}Rs." + String.format(Locale.US, "%,d", p / 100)
    else "${sign}Rs." + String.format(Locale.US, "%,d.%02d", p / 100, p % 100)
}

fun rs(paisa: Int): String = rs(paisa.toLong())

/**
 * A bill as people read it (frontend lib/format.ts billFigures): when the total is in whole
 * rupees, items, discount and line amounts are shown in whole rupees too and the rounding
 * goes into the discount — no separate "Rounding" line; Items − Discount = Total.
 */
class BillFigures(subtotal: Long, discountTotal: Long, total: Long) {
    private val whole = total % 100 == 0L
    fun round(p: Long): Long = if (whole) Math.round(p / 100.0) * 100 else p
    val items: Long = round(subtotal)
    val discount: Long = if (whole) maxOf(0L, items - total) else discountTotal
}

/** "Rs 12.50" typed by a person → paisa; null if it isn't a number. */
fun toPaisa(text: String): Long? = text.replace(",", "").replace("Rs", "").trim().toBigDecimalOrNull()
    ?.movePointRight(2)?.setScale(0, java.math.RoundingMode.HALF_UP)?.toLong()

val METHOD_LABELS = mapOf(
    "cash" to "Cash", "card" to "Card", "jazzcash" to "JazzCash", "easypaisa" to "Easypaisa",
    "bank_transfer" to "Bank transfer", "cheque" to "Cheque", "credit" to "On account",
)

fun methodLabel(method: String) = METHOD_LABELS[method] ?: method.replace('_', ' ').replaceFirstChar { it.uppercase() }

data class PosUnit(val id: Int, val name: String, val multiplier: Int, val isSaleUnit: Boolean, val price: Long?)

/** A row of GET /pos/search or /pos/lookup. */
data class PosProduct(
    val productId: Int,
    val code: String,
    val name: String,
    val generic: String?,
    val manufacturer: String?,
    val isPrescription: Boolean,
    val allowLooseSale: Boolean,
    /** Off: no line or bill discount at the till. */
    val isDiscountable: Boolean,
    val rack: String?,
    val sellable: Long,
    val nextExpiry: String?,
    val units: List<PosUnit>,
    /** Lookup only: the pack that was scanned, and the 2D code's batch when it is held here. */
    val scannedUnitId: Int? = null,
    val batch: ScannedBatch? = null,
    val gs1BatchNo: String? = null,
    /** The row as the API sent it — kept for held bills, which the web till also opens. */
    val raw: JSONObject = JSONObject(),
) {
    /** Packs, smallest first (Tablet, Strip, Box). */
    val saleUnits: List<PosUnit> get() = units.sortedBy { it.multiplier }

    /**
     * The pack scanned, else the one a counter usually sells — as on the web till: the smallest
     * pack above loose (a strip before a box), or loose when the only pack is a big one.
     */
    val defaultUnit: PosUnit get() {
        units.firstOrNull { it.id == scannedUnitId }?.let { return it }
        val sorted = saleUnits
        val packs = sorted.filter { it.multiplier > 1 }
        if (packs.isEmpty()) return sorted.first()
        if (packs.size == 1 && packs[0].multiplier > 30 && allowLooseSale) return sorted.first()
        return packs.first()
    }

    /** "2 Box 3 Strip" from base units. */
    fun describe(base: Long): String {
        if (base <= 0) return "none"
        var left = base
        val parts = mutableListOf<String>()
        for (u in units.sortedByDescending { it.multiplier }) {
            val n = left / u.multiplier
            if (n > 0) { parts += "$n ${u.name}"; left -= n * u.multiplier }
        }
        return parts.joinToString(" ")
    }

    companion object {
        fun from(o: JSONObject) = PosProduct(
            productId = o.getInt("product_id"),
            code = o.optString("code"),
            name = o.optString("name"),
            generic = o.optStringOrNull("generic"),
            manufacturer = o.optStringOrNull("manufacturer"),
            isPrescription = o.optBoolean("is_prescription"),
            allowLooseSale = o.optBoolean("allow_loose_sale", true),
            isDiscountable = o.optBoolean("is_discountable", true),
            rack = o.optStringOrNull("rack"),
            sellable = o.optLong("sellable"),
            nextExpiry = o.optStringOrNull("next_expiry"),
            units = o.optJSONArray("units").objects().map {
                PosUnit(it.getInt("id"), it.optString("name"), it.optInt("multiplier", 1), it.optBoolean("is_sale_unit", true), it.optLongOrNull("price"))
            },
            scannedUnitId = o.optIntOrNull("product_unit_id"),
            batch = o.optJSONObject("batch")?.let { ScannedBatch(it.getInt("id"), it.optString("batch_no"), it.optStringOrNull("expiry_date"), it.optBoolean("expired")) },
            gs1BatchNo = o.optJSONObject("gs1")?.optStringOrNull("batch_no"),
            raw = o,
        )
    }
}

data class ScannedBatch(val id: Int, val batchNo: String, val expiry: String?, val expired: Boolean)

/** One line of the bill being rung up. Prices come back from POST /sales/quote. */
class CartLine(
    val product: PosProduct,
    var unit: PosUnit,
    var quantity: Int,
    var batch: ScannedBatch? = null,
    var discountPercent: Double = 0.0,
) {
    var quote: QuoteLine? = null

    fun toJson(): JSONObject = JSONObject()
        .put("product_unit_id", unit.id)
        .put("quantity", quantity)
        .apply {
            if (discountPercent > 0 && product.isDiscountable) put("discount_percent", discountPercent)
            batch?.let { put("batch_id", it.id) }
        }

    /** As the web till keeps a line in a held bill (so either till can open it). */
    fun toHeld(): JSONObject = JSONObject()
        .put("key", java.util.UUID.randomUUID().toString())
        .put("product", product.raw)
        .put("unitId", unit.id)
        .put("quantity", quantity)
        .put("discount", if (discountPercent > 0) discountPercent.toString() else "")
        .put("batch", batch?.let { JSONObject().put("id", it.id).put("label", it.batchNo) } ?: JSONObject.NULL)

    companion object {
        /** A line of a held bill (made here or on the web till); null if its product is unreadable. */
        fun fromHeld(o: JSONObject): CartLine? = try {
            val p = PosProduct.from(o.getJSONObject("product"))
            val unit = p.units.firstOrNull { it.id == o.optInt("unitId") } ?: p.defaultUnit
            val b = o.optJSONObject("batch")
            CartLine(p, unit, o.optInt("quantity", 1).coerceAtLeast(1),
                b?.let { ScannedBatch(it.getInt("id"), it.optString("label", it.optString("batch_no")), null, false) },
                o.optString("discount").toDoubleOrNull() ?: 0.0)
        } catch (e: Exception) { null }
    }

    /** Before the quote arrives: the list price. */
    val estimate: Long get() = quote?.total ?: ((unit.price ?: 0L) * quantity)
}


data class QuoteLine(
    val total: Long, val unitPrice: Long, val available: Long, val batchNo: String?, val expiry: String?, val warnings: List<String>,
    /** What deals took off this line, and their names. */
    val dealDiscount: Long = 0, val deals: List<String> = emptyList(),
    /** This line's share of the bill discount; own % + that share, as a % of what deals left. */
    val billDiscount: Long = 0, val effectivePercent: Double = 0.0,
    /** Over the discount limit: a manager must approve. */
    val needsApproval: Boolean = false,
)

data class AppliedDeal(val id: Int, val name: String, val discount: Long, val autoApply: Boolean = true)

/** A deal this bill would get but doesn't (a package not picked yet, or one taken off). */
data class AvailableDeal(val id: Int, val name: String, val summary: String, val autoApply: Boolean)

/** A deal found by the till search: picking it puts [lines] on the bill and applies it. */
data class PosDeal(val id: Int, val name: String, val summary: String, val autoApply: Boolean, val lines: List<Triple<PosProduct, Int, Int>>) {
    companion object {
        fun from(o: JSONObject) = PosDeal(
            o.getInt("id"), o.optString("name"), o.optString("summary"), o.optBoolean("auto_apply", true),
            o.optJSONArray("lines").objects().map { Triple(PosProduct.from(it.getJSONObject("product")), it.getInt("product_unit_id"), it.optInt("quantity", 1)) },
        )
    }
}

data class Quote(
    val lines: List<QuoteLine>, val subtotal: Long, val discountTotal: Long, val taxTotal: Long, val rounding: Long, val total: Long,
    val deals: List<AppliedDeal> = emptyList(),
    val availableDeals: List<AvailableDeal> = emptyList(),
    /** "Add 1 more … — free with …". */
    val dealHints: List<String> = emptyList(),
    val needsApproval: Boolean = false,
    /** null = no limit for this user. */
    val discountLimit: Double? = null,
    val billDiscount: Long = 0,
) {
    val figures get() = BillFigures(subtotal, discountTotal, total)

    companion object {
        fun from(o: JSONObject) = Quote(
            lines = o.optJSONArray("lines").objects().map { l ->
                QuoteLine(
                    total = l.optLong("total"), unitPrice = l.optLong("unit_price"), available = l.optLong("available"),
                    batchNo = l.optJSONObject("batch")?.optStringOrNull("batch_no"), expiry = l.optJSONObject("batch")?.optStringOrNull("expiry_date"),
                    warnings = l.optJSONArray("warnings").strings(),
                    dealDiscount = l.optLong("deal_discount"), deals = l.optJSONArray("deals").strings(),
                    billDiscount = l.optLong("bill_discount"), effectivePercent = l.optDouble("effective_percent", 0.0),
                    needsApproval = l.optBoolean("needs_approval"),
                )
            },
            subtotal = o.optLong("subtotal"), discountTotal = o.optLong("discount_total"), taxTotal = o.optLong("tax_total"),
            rounding = o.optLong("rounding"), total = o.optLong("total"),
            deals = o.optJSONArray("deals").objects().map { AppliedDeal(it.optInt("id"), it.optString("name"), it.optLong("discount"), it.optBoolean("auto_apply", true)) },
            availableDeals = o.optJSONArray("available_deals").objects().map { AvailableDeal(it.optInt("id"), it.optString("name"), it.optString("summary"), it.optBoolean("auto_apply", true)) },
            dealHints = o.optJSONArray("deal_hints").strings(),
            needsApproval = o.optBoolean("needs_approval"),
            discountLimit = if (o.isNull("discount_limit") || !o.has("discount_limit")) null else o.optDouble("discount_limit"),
            billDiscount = o.optLong("bill_discount"),
        )
    }
}

/** A discount on the whole bill: "percent" (value %) or "amount" (value paisa). */
data class BillDiscount(val type: String, val value: Double) {
    fun toJson(): JSONObject = JSONObject().put("type", type).put("value", value)
    val label: String get() = if (type == "percent") "${if (value % 1.0 == 0.0) value.toLong().toString() else value.toString()}%" else rs(value.toLong())
}

data class CustomerRef(val id: Int, val code: String, val name: String, val balance: Long?, val onHold: Boolean)

/** GET /settings/till → `receipt`. */
data class ReceiptSettings(
    val headerLines: String = "",
    val footerText: String = "",
    val paperWidth: String = "80",
    val textSize: String = "large",
    val printWidthMm: Int = 64,
    val tearFeedLines: Int = 4,
    val showBatch: Boolean = true,
    val autoPrint: Boolean = true,
) {
    companion object {
        fun from(o: JSONObject) = ReceiptSettings(
            headerLines = o.optString("header_lines"),
            footerText = o.optString("footer_text"),
            paperWidth = o.optString("paper_width", "80"),
            textSize = o.optString("text_size", "large"),
            printWidthMm = o.optInt("print_width_mm", 64),
            tearFeedLines = o.optInt("tear_feed_lines", 4),
            showBatch = o.optBoolean("show_batch", true),
            autoPrint = o.optBoolean("auto_print", true),
        )
    }
}

/** GET /sales/{id}/receipt — everything the printed receipt shows. */
data class ReceiptData(
    val pharmacyName: String,
    val branchLines: List<String>,
    val number: String,
    val date: String,
    val time: String,
    val cashier: String,
    val customer: String?,
    val patientName: String?,
    val doctorName: String?,
    val items: List<Item>,
    val subtotal: Long,
    val discountTotal: Long,
    val taxTotal: Long,
    val rounding: Long,
    val total: Long,
    val payments: List<Payment>,
    val amountReceived: Long?,
    val change: Long,
    val voided: Boolean,
    val fiscalInvoiceNo: String?,
    val settings: ReceiptSettings,
    /** Deals and the bill discount, inside discountTotal (listed under it). */
    val deals: List<Pair<String, Long>> = emptyList(),
    val billDiscount: Pair<String, Long>? = null,
) {
    val figures get() = BillFigures(subtotal, discountTotal, total)

    data class Item(val name: String, val quantity: String, val unit: String, val rate: Long, val discountPercent: Double, val amount: Long, val batch: String?)
    data class Payment(val label: String, val amount: Long, val reference: String?)

    companion object {
        fun from(o: JSONObject): ReceiptData {
            val b = o.optJSONObject("branch") ?: JSONObject()
            return ReceiptData(
                pharmacyName = o.optString("pharmacy_name"),
                branchLines = listOfNotNull(
                    b.optStringOrNull("name"), b.optStringOrNull("address"),
                    b.optStringOrNull("phone")?.let { "Ph: $it" }, b.optStringOrNull("licence_no")?.let { "Lic: $it" },
                ),
                number = o.optString("number"),
                date = o.optString("date"),
                time = o.optString("time"),
                cashier = o.optString("cashier"),
                customer = o.optStringOrNull("customer"),
                patientName = o.optStringOrNull("patient_name"),
                doctorName = o.optStringOrNull("doctor_name"),
                items = o.optJSONArray("items").objects().map {
                    val q = it.optDouble("quantity")
                    Item(it.optString("name"), if (q % 1.0 == 0.0) q.toLong().toString() else q.toString(), it.optString("unit"), it.optLong("rate"),
                        it.optDouble("discount_percent", 0.0), it.optLong("amount"), it.optStringOrNull("batch"))
                },
                subtotal = o.optLong("subtotal"),
                discountTotal = o.optLong("discount_total"),
                taxTotal = o.optLong("tax_total"),
                rounding = o.optLong("rounding"),
                total = o.optLong("total"),
                payments = o.optJSONArray("payments").objects().map { Payment(it.optString("label"), it.optLong("amount"), it.optStringOrNull("reference")) },
                amountReceived = o.optLongOrNull("amount_received"),
                change = o.optLong("change"),
                voided = o.optBoolean("voided"),
                fiscalInvoiceNo = o.optStringOrNull("fiscal_invoice_no"),
                settings = ReceiptSettings.from(o.optJSONObject("settings") ?: JSONObject()),
                deals = o.optJSONArray("deals").objects().map { it.optString("name") to it.optLong("discount") },
                billDiscount = o.optJSONObject("bill_discount")?.let { it.optString("label") to it.optLong("amount") },
            )
        }
    }
}
