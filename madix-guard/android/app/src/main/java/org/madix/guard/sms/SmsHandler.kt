package org.madix.guard.sms

import android.content.Context
import kotlinx.coroutines.runBlocking
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import org.madix.guard.location.LocationEngine
import org.madix.guard.service.GuardService

/**
 * Executes SMS commands offline (docs/PROTOCOL.md section 8, COMMANDS.md). Checks the SMS code,
 * throttles wrong codes, honours the daily cap, and replies with one short ASCII SMS. Side effects
 * (mode, alarm, lock) go through the service; location-only replies use the newest fix.
 */
class SmsHandler(private val context: Context) {

    private val store = GuardStore.get(context)
    private val outbox = Outbox(context)

    fun handle(from: String, body: String) {
        val prefix = store.config.smsPrefix
        val cmd = SmsCommand.parse(body, prefix) ?: return

        if (cmd.type == "help") {
            reply(from, "MADIX Guard: $prefix WHERE/ALARM/LOCK/SILENT/LOST/STATUS/INFO/WIPE <code>")
            return
        }
        if (!store.config.smsAlerts && cmd.type !in SmsCommand.DANGER) {
            // SMS control disabled by the owner, but dangerous commands still work with the PIN flow below.
        }
        if (tooManyWrong()) return
        if (!store.config.verifySmsCode(cmd.code)) {
            recordWrong()
            outbox.addEvent("sms_auth_failed", Json.obj().put("from", mask(from)))
            GuardService.sync(context, "sms")
            return
        }
        clearWrong()

        val reply = runCatching { execute(cmd, from) }.getOrDefault("MADIX Guard: error")
        outbox.addEvent("sms_command", Json.obj().put("command", cmd.type).put("from", mask(from)).put("ok", true))
        if (reply.isNotEmpty()) reply(from, reply)
        GuardService.sync(context, "sms")
    }

    private fun execute(cmd: SmsCommand, from: String): String {
        return when (cmd.type) {
            "where" -> whereReply()
            "track" -> {
                val arg = cmd.firstArg?.lowercase()
                if (arg == "off" || arg == "0") { store.trackingInterval = 0; "MADIX Guard: live tracking off" }
                else {
                    val minutes = cmd.firstArg?.toIntOrNull()?.coerceIn(1, 60) ?: 5
                    store.lastStolenSmsAt = 0
                    "MADIX Guard: location SMS every $minutes min"
                }
            }
            "alarm" -> {
                val arg = cmd.firstArg?.lowercase()
                if (arg == "off") { GuardService.stopAlarm(context); "MADIX Guard: alarm off" }
                else { send(GuardService.ACTION_SYNC); queueCommand("alarm", Json.obj().put("seconds", cmd.firstArg?.toIntOrNull()?.coerceIn(5, 600) ?: 60)); "MADIX Guard: alarm on" }
            }
            "lock" -> { queueCommand("lock", Json.obj()); "MADIX Guard: locking" }
            "silent", "lost", "normal" -> { setMode(cmd.type); "MADIX Guard: mode ${cmd.type}" }
            "guard" -> { val on = cmd.firstArg?.lowercase() != "off"; setMode(if (on) "guard" else "normal"); "MADIX Guard: guard ${if (on) "on" else "off"}" }
            "status" -> statusReply()
            "info" -> infoReply()
            "msg" -> { queueCommand("message", Json.obj().put("text", cmd.args.joinToString(" ")).put("number", store.config.contactNumber)); "MADIX Guard: message set" }
            "photo" -> { queueCommand("photo", Json.obj().put("camera", if (cmd.firstArg?.lowercase() == "back") "back" else "front")); "MADIX Guard: photo queued" }
            "sync" -> { "MADIX Guard: syncing" }
            "wipedata", "wipe" -> dangerous(cmd)
            else -> ""
        }
    }

    private fun dangerous(cmd: SmsCommand): String {
        val pin = cmd.firstArg ?: return "MADIX Guard: owner PIN required"
        if (!store.config.verifyOwnerPin(pin)) return "MADIX Guard: wrong owner PIN"
        queueCommand(if (cmd.type == "wipe") "wipe" else "wipe_data", Json.obj().put("pin", pin))
        return if (cmd.type == "wipe") "MADIX Guard: full wipe started" else "MADIX Guard: sensitive data wipe started"
    }

    private fun whereReply(): String {
        val point = runBlocking { LocationEngine(context).captureOnce("sms") } ?: lastKnownJson()
        ?: return "MADIX Guard: no location yet"
        val lat = point.doubleOrNull("lat") ?: return "MADIX Guard: no location yet"
        val lng = point.doubleOrNull("lng") ?: return "MADIX Guard: no location yet"
        val acc = point.doubleOrNull("acc")?.let { " acc ${it.toInt()}m" } ?: ""
        val bat = point.raw.opt("bat")?.let { " bat $it%" } ?: ""
        return "MADIX Guard: https://maps.google.com/?q=%.5f,%.5f".format(lat, lng) + acc + bat
    }

    private fun statusReply(): String {
        val s = org.madix.guard.device.DeviceStatus(context).build()
        val sims = s.arr("sims")?.size ?: 0
        return "MADIX Guard: bat ${s.intOr("battery", -1)}% net ${s.string("network")} mode ${s.string("mode")} sims $sims"
    }

    private fun infoReply(): String {
        val info = org.madix.guard.device.DeviceInfo(context).collect()
        val cell = info.arr("cells")?.objAt(0)
        val wifiCount = info.arr("wifi")?.size ?: 0
        return if (cell != null)
            "MADIX Guard: cell ${cell.string("mcc")}-${cell.string("mnc")} LAC ${cell.raw.opt("lac")} CID ${cell.raw.opt("cid")} wifi $wifiCount"
        else "MADIX Guard: no cell info, wifi $wifiCount"
    }

    private fun lastKnownJson(): Json.Obj? = outbox.take("locations", 1).lastOrNull()

    private fun setMode(mode: String) {
        store.mode = mode
        outbox.addEvent("mode_changed", Json.obj().put("from", "sms").put("to", mode).put("by", "sms"))
        GuardService.start(context)
    }

    private fun queueCommand(type: String, args: Json.Obj) {
        PendingSmsCommands.add(context, type, args)
        send(GuardService.ACTION_SYNC)
    }

    private fun send(action: String) = GuardService.sync(context, "sms")

    private fun reply(to: String, text: String) {
        if (store.smsCountToday() >= store.config.smsDailyCap) return
        if (SmsSender.send(to, text)) store.recordSmsSent()
    }

    private fun tooManyWrong(): Boolean = SmsThrottle.blocked(context)

    private fun recordWrong() = SmsThrottle.record(context)
    private fun clearWrong() = SmsThrottle.clear(context)

    private fun mask(number: String): String =
        if (number.length <= 4) number else number.take(number.length - 4).replace(Regex("."), "*") + number.takeLast(4)
}
