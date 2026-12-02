package org.madix.guard.core

import android.util.Base64
import java.security.MessageDigest
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/**
 * Request and response signatures, matching the server exactly (docs/PROTOCOL.md section 2).
 * Pinned by SignerTest against the vectors in the protocol document.
 */
object Signer {

    fun sha256Hex(body: ByteArray): String {
        val digest = MessageDigest.getInstance("SHA-256").digest(body)
        val sb = StringBuilder(digest.size * 2)
        for (b in digest) {
            val v = b.toInt() and 0xFF
            sb.append("0123456789abcdef"[v ushr 4])
            sb.append("0123456789abcdef"[v and 0x0F])
        }
        return sb.toString()
    }

    fun canonical(method: String, endpoint: String, query: String, time: String, nonce: String, body: ByteArray): String =
        listOf("GUARD1", method.uppercase(), endpoint, query, time, nonce, sha256Hex(body)).joinToString("\n")

    private fun hmac(secret: ByteArray, message: String): ByteArray {
        val mac = Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(secret, "HmacSHA256"))
        return mac.doFinal(message.toByteArray(Charsets.UTF_8))
    }

    fun signature(secret: ByteArray, canonical: String): String =
        Base64.encodeToString(hmac(secret, canonical), Base64.NO_WRAP)

    /** Verifies the server's answer is bound to our nonce and body (constant time). */
    fun responseSignatureValid(secret: ByteArray, nonce: String, body: ByteArray, header: String?): Boolean {
        if (header.isNullOrEmpty()) return false
        val expected = Base64.encodeToString(hmac(secret, "GUARD1-RESP\n$nonce\n" + sha256Hex(body)), Base64.NO_WRAP)
        return constantTimeEquals(expected, header)
    }

    fun constantTimeEquals(a: String, b: String): Boolean {
        val x = a.toByteArray(Charsets.UTF_8)
        val y = b.toByteArray(Charsets.UTF_8)
        if (x.size != y.size) return false
        var result = 0
        for (i in x.indices) result = result or (x[i].toInt() xor y[i].toInt())
        return result == 0
    }

    fun randomNonce(): String {
        val bytes = ByteArray(18)
        java.security.SecureRandom().nextBytes(bytes)
        return "d" + Base64.encodeToString(bytes, Base64.NO_WRAP or Base64.URL_SAFE or Base64.NO_PADDING)
    }
}
