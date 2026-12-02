package org.madix.guard.core

import android.util.Base64
import javax.crypto.SecretKeyFactory
import javax.crypto.spec.PBEKeySpec

/**
 * Checks the owner PIN and SMS code against the PBKDF2 record the server put in the config
 * (docs/PROTOCOL.md section 6). The server never sends the PINs in clear; the phone verifies
 * every dangerous command and every SMS command locally against this record.
 */
object Pins {

    data class Record(val salt: ByteArray, val iter: Int, val hash: ByteArray) {
        companion object {
            fun from(json: Json.Obj?): Record? {
                json ?: return null
                val salt = json.stringOrNull("salt")?.let { b64(it) } ?: return null
                val hash = json.stringOrNull("hash")?.let { b64(it) } ?: return null
                val iter = json.intOr("iter", 0)
                if (iter < 1000 || iter > 2_000_000 || hash.isEmpty()) return null
                return Record(salt, iter, hash)
            }

            private fun b64(s: String): ByteArray? = try {
                Base64.decode(s, Base64.DEFAULT)
            } catch (_: IllegalArgumentException) {
                null
            }
        }
    }

    fun verify(pin: String, record: Record?): Boolean {
        record ?: return false
        val normalized = Digits.toAscii(pin.trim())
        if (normalized.isEmpty()) return false
        val derived = pbkdf2(normalized, record.salt, record.iter, record.hash.size)
        return MessageDigestEquals(derived, record.hash)
    }

    private fun pbkdf2(pin: String, salt: ByteArray, iterations: Int, length: Int): ByteArray {
        val spec = PBEKeySpec(pin.toCharArray(), salt, iterations, length * 8)
        return SecretKeyFactory.getInstance("PBKDF2WithHmacSHA256").generateSecret(spec).encoded
    }

    @Suppress("FunctionName")
    private fun MessageDigestEquals(a: ByteArray, b: ByteArray): Boolean {
        if (a.size != b.size) return false
        var r = 0
        for (i in a.indices) r = r or (a[i].toInt() xor b[i].toInt())
        return r == 0
    }
}
