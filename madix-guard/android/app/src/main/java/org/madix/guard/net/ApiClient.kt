package org.madix.guard.net

import android.util.Base64
import org.madix.guard.BuildConfig
import org.madix.guard.core.Json
import org.madix.guard.core.Signer
import org.madix.guard.data.GuardStore
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import javax.net.ssl.HttpsURLConnection

/**
 * Talks to the server over the signed protocol (docs/PROTOCOL.md). Every authenticated response
 * is verified against our nonce before it is trusted, so commands and config cannot be injected.
 */
class ApiClient(private val store: GuardStore) {

    class AuthException(val code: String) : IOException(code)

    data class SyncResult(val ok: Boolean, val body: Json.Obj?, val status: Int, val error: String? = null)

    /** Pairs with a one-time code. On success the secret and config are stored. */
    fun pair(serverUrl: String, code: String, device: Json.Obj): Result<Unit> {
        val url = serverUrl.trimEnd('/')
        return try {
            val body = Json.obj().put("code", code).put("device", device.raw).toString().toByteArray()
            val conn = open("$url/api/v1/pair")
            conn.requestMethod = "POST"
            conn.doOutput = true
            conn.setRequestProperty("Content-Type", "application/json")
            conn.outputStream.use { it.write(body) }
            val (status, text) = read(conn)
            val json = Json.parse(text)
            if (status == 200 && json?.boolOr("ok", false) == true) {
                store.savePairing(url, json.intOr("device_id", 0), json.string("secret"))
                json.obj("config")?.let { store.configText = it.toString() }
                val offset = json.longOr("server_time", 0) - System.currentTimeMillis() / 1000
                store.timeOffset = offset
                Result.success(Unit)
            } else {
                Result.failure(IOException(json?.string("error") ?: "pair_failed_$status"))
            }
        } catch (e: Exception) {
            Result.failure(e)
        }
    }

    /**
     * Sends a sync. Retries once on clock_skew after adopting the server offset. Verifies the
     * response signature; an unsigned or mismatched response is dropped.
     */
    fun sync(payload: Json.Obj, wait: Int = 0): SyncResult {
        var retriedSkew = false
        while (true) {
            val result = signedRequest("sync", payload.toString().toByteArray(), if (wait > 0) "wait=$wait" else "", "application/json")
            if (result.status == 401 && result.error == "clock_skew" && !retriedSkew) {
                val serverTime = result.body?.longOr("server_time", 0) ?: 0
                if (serverTime > 0) {
                    store.timeOffset = serverTime - System.currentTimeMillis() / 1000
                    retriedSkew = true
                    continue
                }
            }
            return result
        }
    }

    /** Uploads a JPEG for a command or an intruder/unlock photo. */
    fun uploadPhoto(jpeg: ByteArray, commandId: Long, camera: String, reason: String, t: Long): SyncResult {
        val query = "cmd=$commandId&cam=$camera&t=$t&reason=$reason"
        return signedRequest("photo", jpeg, query, "image/jpeg")
    }

    private fun signedRequest(endpoint: String, body: ByteArray, query: String, contentType: String): SyncResult {
        val secret = store.secret ?: return SyncResult(false, null, 0, "not_paired")
        val deviceId = store.deviceId
        val time = store.now().toString()
        val nonce = Signer.randomNonce()
        val signature = Signer.signature(secret, Signer.canonical("POST", endpoint, query, time, nonce, body))
        val urlStr = store.serverUrl + "/api/v1/" + endpoint + if (query.isNotEmpty()) "?$query" else ""
        return try {
            val conn = open(urlStr)
            conn.requestMethod = "POST"
            conn.doOutput = true
            conn.setRequestProperty("Content-Type", contentType)
            conn.setRequestProperty("X-Guard-Device", deviceId.toString())
            conn.setRequestProperty("X-Guard-Time", time)
            conn.setRequestProperty("X-Guard-Nonce", nonce)
            conn.setRequestProperty("X-Guard-Signature", signature)
            conn.connectTimeout = 15_000
            conn.readTimeout = 40_000
            conn.outputStream.use { it.write(body) }
            val (status, text) = read(conn)
            val responseSig = conn.getHeaderField("X-Guard-Response-Signature")
            val responseBytes = (text ?: "").toByteArray()
            if (!Signer.responseSignatureValid(secret, nonce, responseBytes, responseSig)) {
                return SyncResult(false, null, status, "bad_response_signature")
            }
            val json = Json.parse(text)
            val ok = status == 200 && json?.boolOr("ok", false) == true
            SyncResult(ok, json, status, if (ok) null else json?.string("error") ?: "http_$status")
        } catch (e: Exception) {
            SyncResult(false, null, 0, e.message ?: "io_error")
        }
    }

    private fun open(urlStr: String): HttpURLConnection {
        val conn = URL(urlStr).openConnection() as HttpURLConnection
        conn.connectTimeout = 15_000
        conn.readTimeout = 30_000
        conn.instanceFollowRedirects = false
        conn.setRequestProperty("User-Agent", "MadixGuard/${BuildConfig.VERSION_NAME}")
        conn.setRequestProperty("Accept", "application/json")
        if (conn is HttpsURLConnection) conn.sslSocketFactory = conn.sslSocketFactory
        return conn
    }

    private fun read(conn: HttpURLConnection): Pair<Int, String?> {
        val status = conn.responseCode
        val stream = if (status in 200..299) conn.inputStream else conn.errorStream
        val text = stream?.bufferedReader()?.use { it.readText() }
        conn.disconnect()
        return status to text
    }

    companion object {
        fun base64(bytes: ByteArray): String = Base64.encodeToString(bytes, Base64.NO_WRAP)
    }
}
