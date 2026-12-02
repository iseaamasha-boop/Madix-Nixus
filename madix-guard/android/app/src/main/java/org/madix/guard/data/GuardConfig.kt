package org.madix.guard.data

import org.madix.guard.core.Json
import org.madix.guard.core.Pins

/** The device configuration the server sends in every sync (docs/PROTOCOL.md section 6). */
class GuardConfig(val json: Json.Obj) {
    val version: Int get() = json.intOr("version", 0)
    val mode: String get() = json.string("mode", "normal")
    val intervalNormal: Int get() = json.intOr("interval_normal", 900).coerceIn(60, 3600)
    val intervalLive: Int get() = json.intOr("interval_live", 30).coerceIn(10, 600)
    val smsPrefix: String get() = json.string("sms_prefix", "MX").ifBlank { "MX" }
    val trustedNumbers: List<String> get() = json.arr("trusted_numbers")?.strings() ?: emptyList()
    val lockMessage: String get() = json.string("lock_message", "")
    val contactNumber: String get() = json.string("contact_number", "")
    val autoSilentOnSimChange: Boolean get() = json.boolOr("auto_silent_on_sim_change", true)
    val intruderPhotoAfter: Int get() = json.intOr("intruder_photo_after", 2)
    val smsAlerts: Boolean get() = json.boolOr("sms_alerts", true)
    val smsIntervalStolen: Int get() = json.intOr("sms_interval_stolen", 30)
    val smsDailyCap: Int get() = json.intOr("sms_daily_cap", 20)
    val hardening: Boolean get() = json.boolOr("hardening", true)
    val blockAdb: Boolean get() = json.boolOr("block_adb", true)
    val wipePackages: List<String> get() = json.arr("wipe_packages")?.strings() ?: emptyList()
    val frpAccounts: List<String> get() = json.arr("frp_accounts")?.strings() ?: emptyList()

    val ownerPin: Pins.Record? get() = Pins.Record.from(json.obj("owner_pin"))
    val smsCode: Pins.Record? get() = Pins.Record.from(json.obj("sms_code"))
    val firebase: Json.Obj? get() = json.obj("firebase")

    fun verifyOwnerPin(pin: String): Boolean = Pins.verify(pin, ownerPin)
    fun verifySmsCode(code: String): Boolean = Pins.verify(code, smsCode)

    companion object {
        fun from(text: String?): GuardConfig = GuardConfig(Json.parse(text) ?: Json.obj())
    }
}
