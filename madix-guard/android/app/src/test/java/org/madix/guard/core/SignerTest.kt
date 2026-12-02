package org.madix.guard.core

import android.util.Base64
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/**
 * Pins the same protocol vectors as the server's ProtocolTest (docs/PROTOCOL.md section 9).
 * If either side changes the signing, these two tests diverge and catch it.
 */
@RunWith(RobolectricTestRunner::class)
class SignerTest {

    private val secret = Base64.decode("AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=", Base64.DEFAULT)

    @Test
    fun requestSignatureMatchesTheVector() {
        val body = "{\"stream\":1}".toByteArray()
        assertEquals("6e6688ee2a05ff69e7aa1b571a9f5e14ababa7ca6b77095490c72ca5248e48bf", Signer.sha256Hex(body))
        val canonical = Signer.canonical("POST", "sync", "wait=25", "1733100000", "n0nce-Test_123456", body)
        assertEquals(
            "GUARD1\nPOST\nsync\nwait=25\n1733100000\nn0nce-Test_123456\n6e6688ee2a05ff69e7aa1b571a9f5e14ababa7ca6b77095490c72ca5248e48bf",
            canonical,
        )
        assertEquals("ZFI8aks2OLvA1tteubpGFgkBSLiGM++aCROT4C3CnbQ=", Signer.signature(secret, canonical))
    }

    @Test
    fun responseSignatureIsVerified() {
        val body = "{\"ok\":true}".toByteArray()
        assertTrue(Signer.responseSignatureValid(secret, "n0nce-Test_123456", body, "qkGUZxj0udgIOqkrTIj2NrOboYsYrbGJpbQniVOqmiQ="))
        assertFalse(Signer.responseSignatureValid(secret, "n0nce-Test_123456", body, "wrong"))
        assertFalse(Signer.responseSignatureValid(secret, "other-nonce-00000", body, "qkGUZxj0udgIOqkrTIj2NrOboYsYrbGJpbQniVOqmiQ="))
        assertFalse(Signer.responseSignatureValid(secret, "n0nce-Test_123456", body, null))
    }

    @Test
    fun methodAndQueryAreCanonicalised() {
        val body = ByteArray(0)
        val c = Signer.canonical("post", "photo", "", "1", "nonce0000000000000", body)
        assertTrue(c.startsWith("GUARD1\nPOST\nphoto\n\n1\n"))
    }
}
