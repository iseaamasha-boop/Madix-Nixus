package org.madix.guard.admin

import android.app.admin.DeviceAdminReceiver
import android.content.Context
import android.content.Intent
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import org.madix.guard.service.GuardService
import org.madix.guard.service.IntruderCapture

/** Device admin / owner callbacks: hardening on enable, and unlock-attempt events + intruder photo. */
class GuardAdminReceiver : DeviceAdminReceiver() {

    override fun onEnabled(context: Context, intent: Intent) {
        DpmManager(context).applyAll()
        GuardService.start(context)
    }

    override fun onDisableRequested(context: Context, intent: Intent): CharSequence {
        val store = GuardStore.get(context)
        if (store.isPaired) {
            Outbox(context).addEvent("tamper", Json.obj().put("what", "admin_disable_request"))
            GuardService.sync(context, "tamper")
        }
        return context.getString(org.madix.guard.R.string.admin_disable_warning)
    }

    override fun onPasswordFailed(context: Context, intent: Intent) {
        val store = GuardStore.get(context)
        if (!store.isPaired) return
        val count = failedUnlockCount(context) + 1
        setFailedUnlockCount(context, count)
        Outbox(context).addEvent("unlock_failed", Json.obj().put("count", count))
        val threshold = store.config.intruderPhotoAfter
        if (threshold in 1..count && count <= threshold + 1) {
            IntruderCapture.capture(context, "intruder")
        }
        GuardService.sync(context, "unlock_failed")
    }

    override fun onPasswordSucceeded(context: Context, intent: Intent) {
        val store = GuardStore.get(context)
        if (!store.isPaired) return
        setFailedUnlockCount(context, 0)
        Outbox(context).addEvent("unlock_succeeded", Json.obj())
        if (store.mode == "silent" || store.mode == "lost") {
            IntruderCapture.capture(context, "unlock")
        }
    }

    private fun prefs(context: Context) =
        context.getSharedPreferences("guard_admin", Context.MODE_PRIVATE)

    private fun failedUnlockCount(context: Context): Int = prefs(context).getInt("failed", 0)
    private fun setFailedUnlockCount(context: Context, n: Int) = prefs(context).edit().putInt("failed", n).apply()
}
