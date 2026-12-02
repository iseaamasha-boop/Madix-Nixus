package org.madix.guard.device

import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test

/** SIM-swap detection: identity by operator + number, order-independent. */
class SimDiffTest {

    private fun sim(mcc: String, mnc: String, number: String?) = SimInfo(0, "Carrier", mcc, mnc, 1, number)

    @Test
    fun noChangeWhenSameSet() {
        val a = listOf(sim("425", "05", "+970599"))
        assertNull(SimInfo.diff(a, a))
    }

    @Test
    fun orderDoesNotMatter() {
        val a = listOf(sim("425", "05", "1"), sim("425", "06", "2"))
        val b = listOf(sim("425", "06", "2"), sim("425", "05", "1"))
        assertNull(SimInfo.diff(a, b))
    }

    @Test
    fun detectsSwap() {
        val a = listOf(sim("425", "05", "+970599"))
        val b = listOf(sim("425", "06", "+970560"))
        assertNotNull(SimInfo.diff(a, b))
    }

    @Test
    fun detectsRemoval() {
        val a = listOf(sim("425", "05", "+970599"))
        val change = SimInfo.diff(a, emptyList())
        assertNotNull(change)
    }

    @Test
    fun signalOnlyChangeIsIgnored() {
        // Same operator and number: a different slot/carrier label is not a swap.
        val a = listOf(SimInfo(0, "Jawwal", "425", "05", 1, "+970599"))
        val b = listOf(SimInfo(1, "Jawwal PS", "425", "05", 2, "+970599"))
        assertNull(SimInfo.diff(a, b))
    }
}
