package org.madix.guard.pairing

import android.content.Context
import android.net.Uri
import android.os.Build
import org.madix.guard.BuildConfig
import org.madix.guard.core.Json
import org.madix.guard.data.GuardStore
import org.madix.guard.fcm.FcmSetup
import org.madix.guard.net.ApiClient
import org.madix.guard.service.GuardService

/** Pairs the device from a QR deep link or a typed code, then starts the guard. */
class PairingManager(private val context: Context) {

    data class Link(val server: String, val code: String)

    /** Parses madixguard://pair?u=<server>&c=<code>. */
    fun parseLink(uri: Uri?): Link? {
        if (uri == null || uri.scheme != "madixguard" || uri.host != "pair") return null
        val server = uri.getQueryParameter("u")?.trimEnd('/') ?: return null
        val code = uri.getQueryParameter("c") ?: return null
        if (!server.startsWith("https://") && !server.startsWith("http://")) return null
        return Link(server, code)
    }

    fun pair(server: String, code: String): Result<Unit> {
        val store = GuardStore.get(context)
        val device = Json.obj()
            .put("manufacturer", Build.MANUFACTURER)
            .put("model", Build.MODEL)
            .put("android", Build.VERSION.RELEASE)
            .put("sdk", Build.VERSION.SDK_INT)
            .put("app_version", BuildConfig.VERSION_NAME)
            .put("app_build", BuildConfig.VERSION_CODE)
        val result = ApiClient(store).pair(server, code.trim(), device)
        if (result.isSuccess) {
            FcmSetup.initialize(context)
            GuardService.start(context)
        }
        return result
    }

    companion object {
        fun defaultServer(): String = BuildConfig.DEFAULT_SERVER
    }
}
