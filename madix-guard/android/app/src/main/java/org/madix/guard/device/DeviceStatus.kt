package org.madix.guard.device

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.location.LocationManager
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.net.wifi.WifiManager
import android.os.BatteryManager
import android.os.Build
import android.os.PowerManager
import android.provider.Settings
import android.telephony.SubscriptionManager
import android.telephony.TelephonyManager
import org.madix.guard.BuildConfig
import org.madix.guard.admin.DpmManager
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore

/** Builds the status object the phone reports in every sync (docs/PROTOCOL.md section 3). */
class DeviceStatus(private val context: Context) {

    private val store = GuardStore.get(context)
    private val dpm = DpmManager(context)

    @android.annotation.SuppressLint("MissingPermission") // guarded by the READ_PHONE_STATE check and runCatching
    fun sims(): List<SimInfo> {
        if (!has(Manifest.permission.READ_PHONE_STATE)) return emptyList()
        val out = ArrayList<SimInfo>()
        runCatching {
            val sm = context.getSystemService(Context.TELEPHONY_SUBSCRIPTION_SERVICE) as SubscriptionManager
            @Suppress("DEPRECATION")
            val list = sm.activeSubscriptionInfoList ?: emptyList()
            for (info in list) {
                val mccMnc = info.carrierName?.toString()
                out.add(
                    SimInfo(
                        slot = info.simSlotIndex,
                        carrier = info.carrierName?.toString(),
                        mcc = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) info.mccString else null,
                        mnc = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) info.mncString else null,
                        subId = info.subscriptionId,
                        number = runCatching { info.number }.getOrNull()?.ifBlank { null },
                    )
                )
            }
        }
        return out
    }

    fun build(): Json.Obj {
        val battery = context.getSystemService(Context.BATTERY_SERVICE) as BatteryManager
        val power = context.getSystemService(Context.POWER_SERVICE) as PowerManager
        val sims = sims()
        val status = Json.obj()
            .put("battery", battery.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY))
            .put("charging", battery.isCharging)
            .put("power_save", power.isPowerSaveMode)
            .put("network", networkType())
            .put("mode", store.mode)
            .put("device_owner", dpm.isDeviceOwner)
            .put("admin", dpm.isAdmin)
            .put("hardening", dpm.isDeviceOwner && store.config.hardening)
            .put("location_enabled", locationEnabled())
            .put("airplane", airplaneOn())
            .put("screen_secure", keyguardSecure())
            .put("reset_token", store.flag("reset_token"))
            .put("battery_exempt", power.isIgnoringBatteryOptimizations(context.packageName))
            .put("tracking", store.trackingInterval)
            .put("boot_t", bootTimeSeconds())
            .put("outbox", org.madix.guard.data.Outbox(context).pending())
            .put("app_version", BuildConfig.VERSION_NAME)
            .put("app_build", BuildConfig.VERSION_CODE)
            .put("android", Build.VERSION.RELEASE)
            .put("sdk", Build.VERSION.SDK_INT)
            .put("manufacturer", Build.MANUFACTURER)
            .put("model", Build.MODEL)
            .putOpt("fcm_token", store.fcmToken)

        wifiSsid()?.let { status.put("wifi_ssid", it) }
        operatorName()?.let { status.put("mobile_operator", it) }

        val simsArr = Json.arr()
        sims.forEach { simsArr.add(it.toJson().raw) }
        status.put("sims", simsArr.raw)

        status.put("permissions", permissions().raw)
        return status
    }

    fun permissions(): Json.Obj = Json.obj()
        .put("location", has(Manifest.permission.ACCESS_FINE_LOCATION))
        .put("background_location", has(Manifest.permission.ACCESS_BACKGROUND_LOCATION))
        .put("camera", has(Manifest.permission.CAMERA))
        .put("sms", has(Manifest.permission.RECEIVE_SMS) && has(Manifest.permission.SEND_SMS))
        .put("phone", has(Manifest.permission.READ_PHONE_STATE))
        .put("notifications", if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) has(Manifest.permission.POST_NOTIFICATIONS) else true)

    private fun networkType(): String {
        val cm = context.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
        val caps = cm.getNetworkCapabilities(cm.activeNetwork) ?: return "none"
        return when {
            caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) -> "wifi"
            caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) -> "mobile"
            else -> "other"
        }
    }

    @Suppress("DEPRECATION")
    private fun wifiSsid(): String? {
        if (!has(Manifest.permission.ACCESS_FINE_LOCATION)) return null
        return runCatching {
            val wifi = context.applicationContext.getSystemService(Context.WIFI_SERVICE) as WifiManager
            wifi.connectionInfo.ssid?.trim('"')?.takeIf { it.isNotBlank() && it != "<unknown ssid>" }
        }.getOrNull()
    }

    private fun operatorName(): String? = runCatching {
        (context.getSystemService(Context.TELEPHONY_SERVICE) as TelephonyManager).networkOperatorName?.ifBlank { null }
    }.getOrNull()

    @Suppress("DEPRECATION")
    private fun locationEnabled(): Boolean = runCatching {
        val lm = context.getSystemService(Context.LOCATION_SERVICE) as LocationManager
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) lm.isLocationEnabled
        else lm.isProviderEnabled(LocationManager.GPS_PROVIDER) || lm.isProviderEnabled(LocationManager.NETWORK_PROVIDER)
    }.getOrDefault(false)

    private fun airplaneOn(): Boolean =
        Settings.Global.getInt(context.contentResolver, Settings.Global.AIRPLANE_MODE_ON, 0) != 0

    private fun keyguardSecure(): Boolean = runCatching {
        (context.getSystemService(Context.KEYGUARD_SERVICE) as android.app.KeyguardManager).isDeviceSecure
    }.getOrDefault(false)

    private fun bootTimeSeconds(): Long = (System.currentTimeMillis() - android.os.SystemClock.elapsedRealtime()) / 1000

    private fun has(permission: String): Boolean =
        context.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED
}
