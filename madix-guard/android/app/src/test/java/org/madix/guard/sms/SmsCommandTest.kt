package org.madix.guard.sms

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** The SMS parser: prefix, Arabic/English words, Arabic digits, message tail (COMMANDS.md). */
class SmsCommandTest {

    @Test
    fun parsesEnglishCommand() {
        val c = SmsCommand.parse("MX WHERE 7391", "MX")!!
        assertEquals("where", c.type)
        assertEquals("7391", c.code)
        assertEquals(emptyList<String>(), c.args)
    }

    @Test
    fun parsesArabicWordsAndDigits() {
        val c = SmsCommand.parse("mx مكان ٧٣٩١", "MX")!!
        assertEquals("where", c.type)
        assertEquals("7391", c.code)
    }

    @Test
    fun keepsMessageTailAsOneArgument() {
        val c = SmsCommand.parse("MX MSG 7391 هذا الجوال مسروق اتصل 0599", "MX")!!
        assertEquals("msg", c.type)
        assertEquals("7391", c.code)
        assertEquals("هذا الجوال مسروق اتصل 0599", c.firstArg)
    }

    @Test
    fun parsesAlarmWithSeconds() {
        val c = SmsCommand.parse("MX ALARM 7391 120", "MX")!!
        assertEquals("alarm", c.type)
        assertEquals(listOf("120"), c.args)
    }

    @Test
    fun wipeIsMarkedDangerous() {
        val c = SmsCommand.parse("MX WIPE 7391 482913", "MX")!!
        assertEquals("wipe", c.type)
        assertEquals("7391", c.code)
        assertEquals("482913", c.firstArg)
        assertEquals(true, SmsCommand.DANGER.contains(c.type))
    }

    @Test
    fun ignoresWrongPrefixOrUnknownCommand() {
        assertNull(SmsCommand.parse("hello there", "MX"))
        assertNull(SmsCommand.parse("MX dance 7391", "MX"))
        assertNull(SmsCommand.parse("ZZ WHERE 7391", "MX"))
        assertNull(SmsCommand.parse("", "MX"))
    }

    @Test
    fun helpNeedsNoCode() {
        val c = SmsCommand.parse("MX HELP", "MX")!!
        assertEquals("help", c.type)
    }

    @Test
    fun customPrefixIsHonoured() {
        assertNull(SmsCommand.parse("MX WHERE 7391", "SOS"))
        assertEquals("where", SmsCommand.parse("SOS WHERE 7391", "SOS")!!.type)
    }
}
