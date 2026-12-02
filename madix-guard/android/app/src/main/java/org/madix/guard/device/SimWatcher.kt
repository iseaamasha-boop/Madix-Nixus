package org.madix.guard.device

import android.content.Context
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import org.madix.guard.sms.SmsSender

/**
 * Detects a SIM swap by comparing the current SIMs to the last seen set. On change it records an
 * event, optionally switches to silent mode, and (when a thief's SIM is present) texts the trusted
 * numbers from the new SIM so its number reaches the owner (PLAN.md layer 2).
 */
class SimWatcher(private val context: Context) {

    private val store = GuardStore.get(context)

    fun check() {
        if (!store.isPaired) return
        val current = DeviceStatus(context).sims()
        val currentIds = current.map { it.identity() }.filter { it.isNotBlank() }.toSet()
        val lastIds = GuardStore.parseLastSims(store.lastSims)
        if (lastIds.isEmpty() && current.isNotEmpty()) {
            // First run: remember without alerting.
            store.lastSims = currentIds.joinToString("|")
            return
        }
        if (currentIds == lastIds) return

        val old = lastIds.map { reconstruct(it) }
        Outbox(context).addEvent("sim_changed", SimInfo.Change(old, current).toData())
        store.lastSims = currentIds.joinToString("|")

        if (store.config.autoSilentOnSimChange && store.mode == "normal") {
            store.mode = "silent"
            Outbox(context).addEvent("mode_changed", Json.obj().put("from", "normal").put("to", "silent").put("by", "auto"))
        }

        // Tell the owner from the new SIM, so the thief's number shows up even with no internet.
        if (current.isNotEmpty() && store.config.smsAlerts) {
            notifyTrusted(current)
        }
    }

    private fun notifyTrusted(sims: List<SimInfo>) {
        if (store.smsCountToday() >= store.config.smsDailyCap) return
        val carrier = sims.firstOrNull()?.carrier ?: "unknown"
        val prefix = store.config.smsPrefix
        val text = "MADIX Guard: SIM changed. New SIM: $carrier. Reply $prefix WHERE <code> to locate."
        for (number in store.config.trustedNumbers.take(5)) {
            if (SmsSender.send(number, text)) store.recordSmsSent()
        }
    }

    private fun reconstruct(id: String): SimInfo {
        val parts = id.split("/")
        return SimInfo(null, null, parts.getOrNull(0)?.ifBlank { null }, parts.getOrNull(1)?.ifBlank { null }, null, parts.getOrNull(2)?.ifBlank { null })
    }
}
