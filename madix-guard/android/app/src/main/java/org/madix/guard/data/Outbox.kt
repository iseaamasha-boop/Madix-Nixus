package org.madix.guard.data

import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import org.madix.guard.core.Json

/**
 * Durable queue of locations and events waiting to be synced. Stored in device-protected storage
 * so it works before the first unlock after boot. Each row has a monotonic seq; the server stores
 * a (device, stream, seq) once, so a resend after a lost response is harmless. Rows are deleted
 * only when the server acks a seq at least as high (handled by the caller).
 */
class Outbox(context: Context) : SQLiteOpenHelper(context.protectedContext(), DB_NAME, null, 1) {

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("CREATE TABLE locations (seq INTEGER PRIMARY KEY AUTOINCREMENT, t INTEGER, json TEXT)")
        db.execSQL("CREATE TABLE events (seq INTEGER PRIMARY KEY AUTOINCREMENT, t INTEGER, json TEXT)")
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {}

    @Synchronized
    fun addLocation(fields: Json.Obj): Long = insert("locations", fields)

    @Synchronized
    fun addEvent(type: String, data: Json.Obj, t: Long = System.currentTimeMillis()): Long =
        insert("events", Json.obj().put("t", t).put("type", type).put("data", data.raw), t)

    private fun insert(table: String, fields: Json.Obj, t: Long = System.currentTimeMillis()): Long {
        val db = writableDatabase
        val seq = db.compileStatement("SELECT COALESCE(MAX(seq),0)+1 FROM $table").simpleQueryForLong()
        fields.put("seq", seq)
        if (table == "locations") fields.putOpt("t", fields.raw.opt("t") ?: t)
        val values = android.content.ContentValues().apply {
            put("seq", seq)
            put("t", t)
            put("json", fields.toString())
        }
        db.insert(table, null, values)
        trim(db, table)
        return seq
    }

    /** Up to [limit] oldest rows of a table, as stored JSON objects with their seq set. */
    @Synchronized
    fun take(table: String, limit: Int): List<Json.Obj> {
        val out = ArrayList<Json.Obj>()
        readableDatabase.rawQuery("SELECT json FROM $table ORDER BY seq LIMIT $limit", null).use { c ->
            while (c.moveToNext()) Json.parse(c.getString(0))?.let { out.add(it) }
        }
        return out
    }

    @Synchronized
    fun deleteUpTo(table: String, seq: Long) {
        if (seq > 0) writableDatabase.execSQL("DELETE FROM $table WHERE seq <= ?", arrayOf(seq))
    }

    @Synchronized
    fun count(table: String): Int =
        readableDatabase.compileStatement("SELECT COUNT(*) FROM $table").simpleQueryForLong().toInt()

    fun pending(): Int = count("locations") + count("events")

    private fun trim(db: SQLiteDatabase, table: String) {
        val max = if (table == "locations") MAX_LOCATIONS else MAX_EVENTS
        db.execSQL(
            "DELETE FROM $table WHERE seq <= (SELECT MAX(seq) FROM $table) - ?",
            arrayOf(max)
        )
    }

    companion object {
        const val DB_NAME = "guard_outbox.db"
        const val MAX_LOCATIONS = 20000
        const val MAX_EVENTS = 5000
    }
}

/** Device-protected storage survives reboot and is readable before the first unlock. */
fun Context.protectedContext(): Context =
    if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.N)
        createDeviceProtectedStorageContext() else this
