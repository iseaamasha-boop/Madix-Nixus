package org.madix.guard.location

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.location.Location
import android.os.Looper
import com.google.android.gms.location.LocationRequest
import com.google.android.gms.location.LocationServices
import com.google.android.gms.location.Priority
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.data.Outbox
import kotlin.coroutines.resume
import kotlinx.coroutines.suspendCancellableCoroutine
import com.google.android.gms.location.LocationCallback
import com.google.android.gms.location.LocationResult

/** Gets fixes and writes them to the outbox. Works offline: the outbox is uploaded when a sync succeeds. */
class LocationEngine(private val context: Context) {

    private val client = LocationServices.getFusedLocationProviderClient(context)
    private val outbox = Outbox(context)
    private val store = GuardStore.get(context)

    fun hasPermission(): Boolean =
        context.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED ||
            context.checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED

    /** A single fresh fix, recorded with the given source. Returns the stored point or null. */
    @SuppressLint("MissingPermission")
    suspend fun captureOnce(source: String): Json.Obj? {
        if (!hasPermission()) return null
        val location = currentFix() ?: lastKnown() ?: return null
        return record(location, source)
    }

    @SuppressLint("MissingPermission")
    private suspend fun currentFix(): Location? = suspendCancellableCoroutine { cont ->
        runCatching {
            val cts = com.google.android.gms.tasks.CancellationTokenSource()
            client.getCurrentLocation(Priority.PRIORITY_HIGH_ACCURACY, cts.token)
                .addOnSuccessListener { cont.resume(it) }
                .addOnFailureListener { cont.resume(null) }
            cont.invokeOnCancellation { cts.cancel() }
        }.onFailure { cont.resume(null) }
    }

    @SuppressLint("MissingPermission")
    private suspend fun lastKnown(): Location? = suspendCancellableCoroutine { cont ->
        runCatching {
            client.lastLocation
                .addOnSuccessListener { cont.resume(it) }
                .addOnFailureListener { cont.resume(null) }
        }.onFailure { cont.resume(null) }
    }

    /** Records a fix in the outbox. [source] is one of the protocol sources. */
    fun record(location: Location, source: String): Json.Obj {
        val fields = Json.obj()
            .put("t", location.time.takeIf { it > 0 } ?: System.currentTimeMillis())
            .put("lat", location.latitude)
            .put("lng", location.longitude)
            .putOpt("acc", if (location.hasAccuracy()) location.accuracy.toDouble() else null)
            .putOpt("alt", if (location.hasAltitude()) location.altitude else null)
            .putOpt("spd", if (location.hasSpeed()) location.speed.toDouble() else null)
            .putOpt("brg", if (location.hasBearing()) location.bearing.toDouble() else null)
            .put("prov", mapProvider(location.provider))
            .put("src", source)
            .put("bat", batteryLevel())
        outbox.addLocation(fields)
        return fields
    }

    private var liveCallback: LocationCallback? = null

    /** Starts continuous updates every [intervalSeconds] (live tracking / stolen modes). */
    @SuppressLint("MissingPermission")
    fun startLive(intervalSeconds: Int, source: String = "live") {
        if (!hasPermission()) return
        stopLive()
        val request = LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, intervalSeconds * 1000L)
            .setMinUpdateIntervalMillis(intervalSeconds * 1000L / 2)
            .setWaitForAccurateLocation(false)
            .build()
        val cb = object : LocationCallback() {
            override fun onLocationResult(result: LocationResult) {
                result.lastLocation?.let { record(it, source) }
            }
        }
        liveCallback = cb
        runCatching { client.requestLocationUpdates(request, cb, Looper.getMainLooper()) }
    }

    fun stopLive() {
        liveCallback?.let { client.removeLocationUpdates(it) }
        liveCallback = null
    }

    private fun mapProvider(provider: String?): String = when (provider) {
        "gps" -> "gps"
        "network" -> "network"
        "fused" -> "fused"
        else -> "fused"
    }

    private fun batteryLevel(): Int {
        val bm = context.getSystemService(Context.BATTERY_SERVICE) as android.os.BatteryManager
        return bm.getIntProperty(android.os.BatteryManager.BATTERY_PROPERTY_CAPACITY)
    }
}
