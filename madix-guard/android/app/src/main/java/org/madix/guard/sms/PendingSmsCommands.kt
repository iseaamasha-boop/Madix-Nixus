package org.madix.guard.sms

import android.content.Context
import org.madix.guard.core.Json
import org.madix.guard.data.protectedContext

/**
 * Commands produced by SMS when there is no server reachable. The service drains and runs them
 * locally (alarm, lock, photo, message, wipe…) so offline control works end to end.
 */
object PendingSmsCommands {
    private fun prefs(context: Context) =
        context.protectedContext().getSharedPreferences("guard_sms_cmds", Context.MODE_PRIVATE)

    private var counter: Long = -System.currentTimeMillis()

    @Synchronized
    fun add(context: Context, type: String, args: Json.Obj) {
        val p = prefs(context)
        val list = Json.parse(p.getString("list", "[]").let { "{\"l\":$it}" })?.arr("l") ?: Json.arr()
        // Negative ids mark locally-generated commands so they never collide with server ids.
        val id = counter--
        list.add(Json.obj().put("id", id).put("type", type).put("args", args.raw).raw)
        p.edit().putString("list", list.toString()).apply()
    }

    @Synchronized
    fun drain(context: Context): Json.Arr {
        val p = prefs(context)
        val stored = p.getString("list", "[]") ?: "[]"
        p.edit().remove("list").apply()
        return Json.parse("{\"l\":$stored}")?.arr("l") ?: Json.arr()
    }
}
