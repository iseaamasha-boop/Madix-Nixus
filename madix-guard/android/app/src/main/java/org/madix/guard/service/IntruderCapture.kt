package org.madix.guard.service

import android.content.Context
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import org.madix.guard.data.GuardStore
import org.madix.guard.location.LocationEngine
import org.madix.guard.net.ApiClient

/** Takes a front photo and a location on an unlock attempt, uploads them when connectivity allows. */
object IntruderCapture {
    fun capture(context: Context, reason: String) {
        val store = GuardStore.get(context)
        CoroutineScope(Dispatchers.IO).launch {
            runCatching { LocationEngine(context).captureOnce("screen") }
            val jpeg = runCatching { CameraCapture(context).capture("front") }.getOrNull()
            if (jpeg != null) {
                ApiClient(store).uploadPhoto(jpeg, 0, "front", reason, System.currentTimeMillis())
            }
            GuardService.sync(context, reason)
        }
    }
}
