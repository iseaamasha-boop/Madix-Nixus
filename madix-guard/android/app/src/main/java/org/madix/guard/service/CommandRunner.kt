package org.madix.guard.service

import android.content.Context
import android.content.Intent
import kotlinx.coroutines.runBlocking
import org.madix.guard.admin.DpmManager
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import org.madix.guard.device.DeviceInfo
import org.madix.guard.location.LocationEngine
import org.madix.guard.net.ApiClient

/**
 * Runs the commands the server delivers (docs/PROTOCOL.md section 4). Each command is run once
 * (ids are remembered), dangerous ones re-check the owner PIN on the device, and every command
 * produces an ack (received/done/failed) that the next sync carries back.
 */
class CommandRunner(
    private val context: Context,
    private val store: GuardStore,
    private val api: ApiClient,
    private val outbox: Outbox,
    private val location: LocationEngine,
) {
    private val acks = Json.arr()
    private val dpm = DpmManager(context)
    private val alarm = AlarmPlayer(context)

    @Synchronized
    fun drainAcks(): Json.Arr {
        val out = Json.arr()
        for (a in acks) out.add(a.raw)
        acks.raw.let { while (it.length() > 0) it.remove(0) }
        return out
    }

    fun runAll(commands: Json.Arr) {
        for (c in commands) runOne(c)
    }

    private fun runOne(cmd: Json.Obj) {
        val id = cmd.longOr("id", 0)
        val type = cmd.string("type")
        if (id <= 0 || type.isEmpty()) return
        if (store.wasHandled(id)) { ack(id, "done", Json.obj()); return }
        ack(id, "received", Json.obj())
        val args = cmd.obj("args") ?: Json.obj()
        val result = runCatching { execute(type, args) }.getOrElse { Json.obj().put("error", "exception").put("message", it.message) }
        if (result.has("error")) {
            ack(id, "failed", result)
        } else {
            store.markHandled(id)
            ack(id, "done", result)
        }
    }

    private fun execute(type: String, args: Json.Obj): Json.Obj = when (type) {
        "locate" -> locate()
        "track" -> track(args.intOr("interval", 0))
        "alarm" -> alarmCmd(args)
        "lock" -> { dpm.lockNow(); Json.obj() }
        "message" -> message(args)
        "mode" -> changeMode(args.string("mode"), "command")
        "photo" -> photo(args.string("camera", "front"))
        "info" -> DeviceInfo(context).collect()
        "sync" -> Json.obj()
        "passcode" -> passcode(args)
        "wipe_data" -> wipeData(args)
        "wipe" -> wipe(args)
        "release" -> release(args)
        else -> error("unknown")
    }

    private fun locate(): Json.Obj {
        val point = runBlocking { location.captureOnce("command") } ?: return Json.obj().put("error", "no_fix")
        return Json.obj()
            .put("lat", point.raw.opt("lat")).put("lng", point.raw.opt("lng"))
            .putOpt("acc", point.raw.opt("acc")).put("prov", point.string("prov"))
            .put("t", point.longOr("t", 0))
    }

    private fun track(interval: Int): Json.Obj {
        store.trackingInterval = if (interval in 10..600) interval else 0
        if (store.trackingInterval > 0) location.startLive(store.trackingInterval) else location.stopLive()
        GuardService.start(context)
        return Json.obj()
    }

    private fun alarmCmd(args: Json.Obj): Json.Obj {
        if (args.boolOr("stop", false)) { alarm.stop(); return Json.obj() }
        val seconds = args.intOr("seconds", 60).coerceIn(5, 600)
        alarm.play(seconds)
        return Json.obj()
    }

    fun stopAlarm() = alarm.stop()

    private fun message(args: Json.Obj): Json.Obj {
        val text = args.string("text")
        store.flag("has_lock_message", text.isNotEmpty())
        LockMessageStore.set(context, text, args.string("number"))
        if (store.mode == "lost") org.madix.guard.ui.LostActivity.show(context)
        return Json.obj()
    }

    private fun changeMode(mode: String, by: String): Json.Obj {
        if (mode !in listOf("normal", "guard", "silent", "lost")) return Json.obj().put("error", "bad_mode")
        val from = store.mode
        store.mode = mode
        if (mode == "guard") store.guardAnchor = null
        outbox.addEvent("mode_changed", Json.obj().put("from", from).put("to", mode).put("by", by))
        GuardService.start(context)
        return Json.obj()
    }

    private fun photo(camera: String): Json.Obj {
        val cam = if (camera == "back") "back" else "front"
        val jpeg = CameraCapture(context).capture(cam) ?: return Json.obj().put("error", "camera_failed")
        val res = api.uploadPhoto(jpeg, 0, cam, "command", System.currentTimeMillis())
        return if (res.ok) Json.obj().put("photo_id", res.body?.longOr("photo_id", 0)) else Json.obj().put("error", "upload_failed")
    }

    private fun passcode(args: Json.Obj): Json.Obj {
        if (!store.config.verifyOwnerPin(args.string("pin"))) return Json.obj().put("error", "wrong_pin")
        if (!dpm.isDeviceOwner) return Json.obj().put("error", "not_device_owner")
        val ok = dpm.resetPasscode(args.string("new"))
        return if (ok) Json.obj() else Json.obj().put("error", "reset_token_inactive")
    }

    private fun wipeData(args: Json.Obj): Json.Obj {
        if (!store.config.verifyOwnerPin(args.string("pin"))) return Json.obj().put("error", "wrong_pin")
        val cleared = Json.arr()
        var files = 0
        if (dpm.isDeviceOwner) {
            for (pkg in store.config.wipePackages) {
                if (runCatching { clearAppData(pkg) }.getOrDefault(false)) cleared.add(pkg)
            }
            files = SensitiveFiles.wipe(context)
        }
        return Json.obj().put("cleared", cleared.raw).put("files", files)
    }

    private fun wipe(args: Json.Obj): Json.Obj {
        if (!store.config.verifyOwnerPin(args.string("pin"))) return Json.obj().put("error", "wrong_pin")
        // Report done first (the sync carrying this ack goes out before the wipe starts).
        android.os.Handler(context.mainLooper).postDelayed({ dpm.wipeData() }, 4000)
        return Json.obj()
    }

    private fun release(args: Json.Obj): Json.Obj {
        if (!store.config.verifyOwnerPin(args.string("pin"))) return Json.obj().put("error", "wrong_pin")
        dpm.release()
        return Json.obj()
    }

    private fun clearAppData(pkg: String): Boolean {
        if (android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.P) return false
        val dpmSys = context.getSystemService(Context.DEVICE_POLICY_SERVICE) as android.app.admin.DevicePolicyManager
        var ok = false
        runCatching {
            dpmSys.clearApplicationUserData(dpm.admin, pkg, { it.run() }, { _, success -> ok = success })
        }
        return ok
    }

    @Synchronized
    private fun ack(id: Long, status: String, result: Json.Obj) {
        val a = Json.obj().put("id", id).put("status", status).put("t", System.currentTimeMillis())
        if (status == "done" || status == "failed") a.put("result", result.raw)
        acks.add(a.raw)
    }
}
