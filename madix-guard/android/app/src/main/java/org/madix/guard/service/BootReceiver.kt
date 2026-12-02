package org.madix.guard.service

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Build
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox

/** Restarts the guard on boot (even before the first unlock) and records boot/shutdown events. */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val store = GuardStore.get(context)
        if (!store.isPaired) return
        when (intent.action) {
            Intent.ACTION_SHUTDOWN -> {
                Outbox(context).addEvent("shutdown", Json.obj())
            }
            else -> {
                val locked = Build.VERSION.SDK_INT >= Build.VERSION_CODES.N &&
                    !(context.getSystemService(Context.USER_SERVICE) as android.os.UserManager).isUserUnlocked
                Outbox(context).addEvent("boot", Json.obj().put("locked", locked))
                GuardService.start(context)
            }
        }
    }
}
