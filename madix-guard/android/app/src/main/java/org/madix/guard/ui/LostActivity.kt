package org.madix.guard.ui

import android.app.Activity
import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.view.WindowManager
import android.widget.LinearLayout
import android.widget.TextView
import androidx.core.content.ContextCompat
import org.madix.guard.admin.DpmManager
import org.madix.guard.data.GuardStore
import org.madix.guard.service.LockMessageStore

/**
 * Full-screen "this phone is stolen" cover for lost mode. As device owner it enters lock task,
 * so Home/Recents/quick-settings cannot leave it. The owner clears it by sending /normal.
 */
class LostActivity : Activity() {

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        window.addFlags(
            WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or
                WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
                WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON or
                WindowManager.LayoutParams.FLAG_DISMISS_KEYGUARD
        )
        val dpm = DpmManager(this)
        dpm.setStatusBarDisabled(true)
        render()
        dpm.startLockTask(this)
    }

    override fun onResume() {
        super.onResume()
        if (GuardStore.get(this).mode != "lost") { finishAndRemove(); return }
        render()
    }

    private fun render() {
        val message = LockMessageStore.text(this).ifBlank { getString(org.madix.guard.R.string.lost_default) }
        val number = LockMessageStore.number(this)
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(ContextCompat.getColor(this@LostActivity, android.R.color.black))
            gravity = android.view.Gravity.CENTER
            setPadding(60, 60, 60, 60)
        }
        root.addView(TextView(this).apply {
            text = "🔒"
            textSize = 64f
            gravity = android.view.Gravity.CENTER
        })
        root.addView(TextView(this).apply {
            text = message
            textSize = 22f
            setTextColor(0xFFFFFFFF.toInt())
            gravity = android.view.Gravity.CENTER
            setPadding(0, 40, 0, 0)
        })
        if (number.isNotBlank()) {
            root.addView(TextView(this).apply {
                text = getString(org.madix.guard.R.string.lost_contact, number)
                textSize = 20f
                setTextColor(0xFF8FB4FF.toInt())
                gravity = android.view.Gravity.CENTER
                setPadding(0, 30, 0, 0)
            })
        }
        setContentView(root)
    }

    override fun onBackPressed() { /* trap back */ }

    private fun finishAndRemove() {
        runCatching { DpmManager(this).setStatusBarDisabled(false); stopLockTask() }
        finish()
    }

    companion object {
        fun show(context: Context) {
            if (GuardStore.get(context).mode != "lost") return
            val intent = Intent(context, LostActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            runCatching { context.startActivity(intent) }
        }

        fun dismiss(context: Context) {
            // The activity checks the mode in onResume and finishes itself; broadcasting a no-op
            // bring-to-front is unnecessary. Nothing to do here when not in lost mode.
        }
    }
}
