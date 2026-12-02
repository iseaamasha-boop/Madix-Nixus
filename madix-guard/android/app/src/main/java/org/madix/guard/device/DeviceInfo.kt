package org.madix.guard.device

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.telephony.CellInfoGsm
import android.telephony.CellInfoLte
import android.telephony.CellInfoWcdma
import android.telephony.TelephonyManager
import org.madix.guard.core.Json

/** Nearby cell towers and Wi-Fi networks for the "info" command (helps locate indoors). */
class DeviceInfo(private val context: Context) {

    fun collect(): Json.Obj {
        val out = Json.obj()
        out.put("network", network().raw)
        val sims = Json.arr()
        DeviceStatus(context).sims().forEach { sims.add(it.toJson().raw) }
        out.put("sims", sims.raw)
        out.put("cells", cells().raw)
        out.put("wifi", wifi().raw)
        return out
    }

    private fun network(): Json.Obj {
        val cm = context.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
        val caps = cm.getNetworkCapabilities(cm.activeNetwork)
        val type = when {
            caps == null -> "none"
            caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) -> "wifi"
            caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) -> "mobile"
            else -> "other"
        }
        return Json.obj().put("type", type)
    }

    @Suppress("DEPRECATION")
    private fun cells(): Json.Arr {
        val arr = Json.arr()
        if (android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.P) return arr
        if (context.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) return arr
        runCatching {
            val tm = context.getSystemService(Context.TELEPHONY_SERVICE) as TelephonyManager
            val info = tm.allCellInfo ?: return arr
            for (cell in info.take(6)) {
                val obj = when (cell) {
                    is CellInfoLte -> Json.obj().put("type", "lte")
                        .put("mcc", cell.cellIdentity.mccString).put("mnc", cell.cellIdentity.mncString)
                        .put("lac", cell.cellIdentity.tac).put("cid", cell.cellIdentity.ci)
                        .put("dbm", cell.cellSignalStrength.dbm)
                    is CellInfoGsm -> Json.obj().put("type", "gsm")
                        .put("mcc", cell.cellIdentity.mccString).put("mnc", cell.cellIdentity.mncString)
                        .put("lac", cell.cellIdentity.lac).put("cid", cell.cellIdentity.cid)
                        .put("dbm", cell.cellSignalStrength.dbm)
                    is CellInfoWcdma -> Json.obj().put("type", "wcdma")
                        .put("mcc", cell.cellIdentity.mccString).put("mnc", cell.cellIdentity.mncString)
                        .put("lac", cell.cellIdentity.lac).put("cid", cell.cellIdentity.cid)
                        .put("dbm", cell.cellSignalStrength.dbm)
                    else -> null
                }
                obj?.let { arr.add(it.raw) }
            }
        }
        return arr
    }

    @Suppress("DEPRECATION")
    private fun wifi(): Json.Arr {
        val arr = Json.arr()
        if (context.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) return arr
        runCatching {
            val wifi = context.applicationContext.getSystemService(Context.WIFI_SERVICE) as android.net.wifi.WifiManager
            for (scan in wifi.scanResults.sortedByDescending { it.level }.take(8)) {
                arr.add(Json.obj().put("ssid", scan.SSID).put("bssid", scan.BSSID).put("level", scan.level).raw)
            }
        }
        return arr
    }
}
