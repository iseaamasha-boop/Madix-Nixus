package org.madix.guard.service

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.BatteryManager
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import org.madix.guard.location.LocationEngine
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch

/** On low battery: a last location and a "last message" so the owner gets a final fix before it dies. */
class PowerReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val store = GuardStore.get(context)
        if (!store.isPaired) return
        if (intent.action != Intent.ACTION_BATTERY_LOW) return
        val level = batteryLevel(context)
        val type = if (level <= 5) "battery_critical" else "battery_low"
        Outbox(context).addEvent(type, Json.obj().put("level", level))
        val pending = goAsync()
        CoroutineScope(Dispatchers.IO).launch {
            runCatching { LocationEngine(context).captureOnce("battery") }
            GuardService.sync(context, "battery")
            pending.finish()
        }
    }

    private fun batteryLevel(context: Context): Int {
        val bm = context.getSystemService(Context.BATTERY_SERVICE) as BatteryManager
        return bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY)
    }
}
