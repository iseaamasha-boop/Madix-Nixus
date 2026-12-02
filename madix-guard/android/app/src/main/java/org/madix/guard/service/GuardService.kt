package org.madix.guard.service

import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import org.madix.guard.admin.DpmManager
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import org.madix.guard.device.DeviceStatus
import org.madix.guard.location.LocationEngine
import org.madix.guard.net.ApiClient

/**
 * The always-on foreground service. Runs the sync loop, picks the cadence from the mode, uploads
 * the offline outbox, applies config and runs commands. Kept alive by startForeground and restarted
 * by START_STICKY, by the boot receiver and by the owner-granted battery exemption.
 */
class GuardService : Service() {

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private lateinit var store: GuardStore
    private lateinit var api: ApiClient
    private lateinit var outbox: Outbox
    private lateinit var location: LocationEngine
    private lateinit var runner: CommandRunner
    private var loop: Job? = null
    @Volatile private var wakeRequested = false

    override fun onCreate() {
        super.onCreate()
        store = GuardStore.get(this)
        api = ApiClient(store)
        outbox = Outbox(this)
        location = LocationEngine(this)
        runner = CommandRunner(this, store, api, outbox, location)
        Notifications.ensureChannels(this)
        startInForeground()
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        startInForeground()
        if (!store.isPaired) {
            stopSelf()
            return START_NOT_STICKY
        }
        DpmManager(this).applyAll()
        applyModeSideEffects()
        when (intent?.action) {
            ACTION_SYNC -> wake(intent.getStringExtra(EXTRA_REASON) ?: "wake")
            ACTION_ALARM_STOP -> runner.stopAlarm()
        }
        ensureLoop()
        return START_STICKY
    }

    private fun startInForeground() {
        val notification = Notifications.foreground(this, store.mode)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            val type = ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION or
                (if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE else 0)
            runCatching { startForeground(Notifications.FOREGROUND_ID, notification, type) }
                .onFailure { startForeground(Notifications.FOREGROUND_ID, notification) }
        } else {
            startForeground(Notifications.FOREGROUND_ID, notification)
        }
    }

    private fun ensureLoop() {
        if (loop?.isActive == true) return
        loop = scope.launch { syncLoop() }
    }

    private suspend fun syncLoop() {
        while (scope.isActive && store.isPaired) {
            val stolen = store.mode == "silent" || store.mode == "lost"
            val live = stolen || store.trackingInterval > 0
            val wait = if (live) ApiClient.MAX_WAIT else 0
            val result = runCatching { syncOnce(wait) }.getOrDefault(false)
            val base = when {
                store.trackingInterval > 0 -> store.trackingInterval
                stolen -> store.config.intervalLive
                else -> store.config.intervalNormal
            }
            var slept = 0
            val target = if (result) base else minOf(base, 60)
            while (slept < target && scope.isActive) {
                if (wakeRequested) { wakeRequested = false; break }
                delay(1000)
                slept++
            }
        }
    }

    /** One sync: status + outbox batches + command acks, then apply the answer. */
    private suspend fun syncOnce(wait: Int): Boolean {
        runCatching { org.madix.guard.device.SimWatcher(this).check() }
        val payload = Json.obj().put("stream", store.stream)
        payload.put("status", DeviceStatus(this).build().raw)
        val locations = outbox.take("locations", 400)
        val events = outbox.take("events", 150)
        if (locations.isNotEmpty()) payload.put("locations", toArray(locations))
        if (events.isNotEmpty()) payload.put("events", toArray(events))
        // Run any commands SMS queued while offline, then carry their acks too.
        org.madix.guard.sms.PendingSmsCommands.drain(this).let { if (it.size > 0) runner.runAll(it) }
        val acks = runner.drainAcks()
        if (acks.size > 0) payload.put("acks", acks.raw)

        val res = api.sync(payload, wait)
        if (!res.ok || res.body == null) return false
        val body = res.body
        body.obj("ack")?.let { ack ->
            outbox.deleteUpTo("locations", ack.longOr("locations", 0))
            outbox.deleteUpTo("events", ack.longOr("events", 0))
        }
        body.obj("config")?.let {
            val before = store.config.version
            store.configText = it.toString()
            if (it.intOr("version", 0) != before) DpmManager(this).applyAll()
        }
        body.arr("commands")?.let { runner.runAll(it) }
        applyModeSideEffects()
        return true
    }

    private fun applyModeSideEffects() {
        val stolen = store.mode == "silent" || store.mode == "lost"
        if (store.trackingInterval > 0) location.startLive(store.trackingInterval)
        else if (stolen) location.startLive(store.config.intervalLive, "live")
        else location.stopLive()
        if (store.mode == "lost") org.madix.guard.ui.LostActivity.show(this)
        else org.madix.guard.ui.LostActivity.dismiss(this)
        runCatching { startForeground(Notifications.FOREGROUND_ID, Notifications.foreground(this, store.mode)) }
    }

    private fun wake(reason: String) {
        wakeRequested = true
        acquireBrief()
        ensureLoop()
    }

    private fun acquireBrief() {
        val pm = getSystemService(Context.POWER_SERVICE) as PowerManager
        val lock = pm.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "madix:wake")
        runCatching { lock.acquire(30_000) }
        scope.launch { delay(29_000); runCatching { if (lock.isHeld) lock.release() } }
    }

    private fun toArray(items: List<Json.Obj>): org.json.JSONArray {
        val arr = org.json.JSONArray()
        items.forEach { arr.put(it.raw) }
        return arr
    }

    override fun onDestroy() {
        location.stopLive()
        runner.stopAlarm()
        scope.cancel()
        if (store.isPaired) runCatching { start(applicationContext) }
        super.onDestroy()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    companion object {
        const val ACTION_SYNC = "org.madix.guard.SYNC"
        const val ACTION_ALARM_STOP = "org.madix.guard.ALARM_STOP"
        const val EXTRA_REASON = "reason"
        const val MAX_WAIT_UNUSED = 0

        fun start(context: Context) {
            if (!GuardStore.get(context).isPaired) return
            val intent = Intent(context, GuardService::class.java)
            runCatching {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) context.startForegroundService(intent)
                else context.startService(intent)
            }
        }

        fun sync(context: Context, reason: String) {
            if (!GuardStore.get(context).isPaired) return
            val intent = Intent(context, GuardService::class.java).setAction(ACTION_SYNC).putExtra(EXTRA_REASON, reason)
            runCatching {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) context.startForegroundService(intent)
                else context.startService(intent)
            }
        }

        fun stopAlarm(context: Context) {
            val intent = Intent(context, GuardService::class.java).setAction(ACTION_ALARM_STOP)
            runCatching { context.startService(intent) }
        }
    }
}

/** Shared cap for the long-poll wait, matching the server. */
val ApiClient.Companion.MAX_WAIT: Int get() = 25
