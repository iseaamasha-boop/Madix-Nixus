package org.madix.guard.ui

import android.Manifest
import android.content.pm.PackageManager
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import org.madix.guard.R
import org.madix.guard.admin.DpmManager
import org.madix.guard.data.GuardStore

@Composable
fun StatusScreen(
    store: GuardStore,
    dpm: DpmManager,
    onRequestPermissions: () -> Unit,
    onBatteryExemption: () -> Unit,
    onOpenSettings: () -> Unit,
    onRefresh: () -> Unit,
) {
    val context = LocalContext.current
    val modeName = when (store.mode) {
        "silent" -> stringResource(R.string.mode_silent)
        "lost" -> stringResource(R.string.mode_lost)
        "guard" -> stringResource(R.string.mode_guard)
        else -> stringResource(R.string.mode_normal)
    }

    Text(stringResource(R.string.app_name), fontWeight = FontWeight.Bold, fontSize = 24.sp)
    Text(stringResource(R.string.status_connected, store.serverUrl), fontSize = 13.sp)

    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text(stringResource(R.string.status_mode, modeName), fontWeight = FontWeight.Bold)
            Text(stringResource(R.string.status_protected), fontSize = 13.sp)
        }
    }

    // Device Owner: the key protection. Show the ADB command when not yet owner.
    if (!dpm.isDeviceOwner) {
        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(stringResource(R.string.owner_title), fontWeight = FontWeight.Bold, color = MaterialTheme.colorScheme.error)
                Text(stringResource(R.string.owner_steps))
                Text(
                    "adb shell dpm set-device-owner org.madix.guard/.admin.GuardAdminReceiver",
                    fontFamily = FontFamily.Monospace,
                    fontSize = 12.sp,
                    style = TextStyle(textDirection = TextDirection.Ltr),
                    modifier = Modifier.padding(vertical = 4.dp),
                )
                Text(stringResource(R.string.owner_note), fontSize = 12.sp)
            }
        }
    }

    // Permission checklist.
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text(stringResource(R.string.perms_title), fontWeight = FontWeight.Bold)
            CheckRow(stringResource(R.string.perm_location), has(context, Manifest.permission.ACCESS_FINE_LOCATION))
            CheckRow(stringResource(R.string.perm_background), has(context, Manifest.permission.ACCESS_BACKGROUND_LOCATION))
            CheckRow(stringResource(R.string.perm_camera), has(context, Manifest.permission.CAMERA))
            CheckRow(stringResource(R.string.perm_sms), has(context, Manifest.permission.RECEIVE_SMS) && has(context, Manifest.permission.SEND_SMS))
            CheckRow(stringResource(R.string.perm_phone), has(context, Manifest.permission.READ_PHONE_STATE))
            CheckRow(stringResource(R.string.perm_owner), dpm.isDeviceOwner)
            Row(Modifier.fillMaxWidth().padding(top = 6.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Button(onClick = onRequestPermissions) { Text(stringResource(R.string.perms_grant)) }
                OutlinedButton(onClick = onBatteryExemption) { Text(stringResource(R.string.perms_battery)) }
            }
            OutlinedButton(onClick = onOpenSettings, modifier = Modifier.fillMaxWidth()) {
                Text(stringResource(R.string.perms_system_settings))
            }
        }
    }

    Text(stringResource(R.string.status_footer), fontSize = 12.sp)
}

@Composable
private fun CheckRow(label: String, ok: Boolean) {
    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        Text(if (ok) "✅" else "⬜")
        Text(label)
    }
}

private fun has(context: android.content.Context, permission: String): Boolean =
    context.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED
