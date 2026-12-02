package org.madix.guard.core

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/** Same PBKDF2 vector as the server (docs/PROTOCOL.md section 9), plus Arabic-digit handling. */
@RunWith(RobolectricTestRunner::class)
class PinsTest {

    private val record = Pins.Record.from(
        Json.obj().put("salt", "c2FsdHNhbHRzYWx0c2FsdA==").put("iter", 60000).put("hash", "DtSLBvQHAQ/R5rXXS0Av6Sfuv/HVItDSLT6YN39doPo=")
    )

    @Test
    fun matchesTheServerVector() {
        assertTrue(Pins.verify("123456", record))
        assertFalse(Pins.verify("123457", record))
    }

    @Test
    fun acceptsArabicDigits() {
        assertTrue(Pins.verify("١٢٣٤٥٦", record))
        assertTrue(Pins.verify(" ١٢٣٤٥٦ ", record))
    }

    @Test
    fun refusesWeakRecords() {
        assertFalse(Pins.verify("123456", null))
        val lowIter = Pins.Record.from(Json.obj().put("salt", "c2FsdA==").put("iter", 10).put("hash", "AAAA"))
        assertFalse(Pins.verify("123456", lowIter))
    }
}
