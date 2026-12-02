package org.madix.guard.device

import org.madix.guard.core.Json

/** A SIM as reported in status and events (docs/PROTOCOL.md). */
data class SimInfo(
    val slot: Int?,
    val carrier: String?,
    val mcc: String?,
    val mnc: String?,
    val subId: Int?,
    val number: String?,
) {
    /** Identity used to tell SIMs apart across reads: operator + subscriber number, not signal or slot. */
    fun identity(): String = listOf(mcc ?: "", mnc ?: "", (number ?: "").filter { it.isDigit() }).joinToString("/")

    fun toJson(): Json.Obj = Json.obj()
        .put("slot", slot).put("carrier", carrier).put("mcc", mcc)
        .put("mnc", mnc).put("sub_id", subId).put("number", number)

    companion object {
        /**
         * Compares the SIMs by identity. Returns the change to report, or null when nothing
         * meaningful changed (same set of operators/numbers, regardless of order).
         */
        fun diff(old: List<SimInfo>, current: List<SimInfo>): Change? {
            val oldIds = old.map { it.identity() }.toSet()
            val newIds = current.map { it.identity() }.toSet()
            if (oldIds == newIds) return null
            return Change(old, current)
        }
    }

    data class Change(val old: List<SimInfo>, val new: List<SimInfo>) {
        fun toData(): Json.Obj {
            val o = Json.arr(); old.forEach { o.add(it.toJson().raw) }
            val n = Json.arr(); new.forEach { n.add(it.toJson().raw) }
            return Json.obj().put("old", o.raw).put("new", n.raw)
        }
    }
}
