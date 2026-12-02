package org.madix.guard.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.madix.guard.R

@Composable
fun PairingScreen(
    initialServer: String,
    initialCode: String,
    onPair: (String, String) -> Result<Unit>,
    onPaired: () -> Unit,
) {
    var server by remember { mutableStateOf(initialServer) }
    var code by remember { mutableStateOf(initialCode) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()

    Text(stringResource(R.string.app_name), fontWeight = FontWeight.Bold, fontSize = 26.sp)
    Text(stringResource(R.string.pair_intro))

    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            OutlinedTextField(
                value = server,
                onValueChange = { server = it },
                label = { Text(stringResource(R.string.pair_server)) },
                singleLine = true,
                textStyle = TextStyle(textDirection = TextDirection.Ltr),
                modifier = Modifier.fillMaxWidth(),
            )
            OutlinedTextField(
                value = code,
                onValueChange = { code = it.uppercase() },
                label = { Text(stringResource(R.string.pair_code)) },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password),
                textStyle = TextStyle(textDirection = TextDirection.Ltr, fontSize = 20.sp),
                modifier = Modifier.fillMaxWidth(),
            )
            error?.let { Text(it, color = androidx.compose.material3.MaterialTheme.colorScheme.error) }
            Button(
                onClick = {
                    error = null
                    busy = true
                    scope.launch {
                        val result = withContext(Dispatchers.IO) { onPair(server.trim(), code.trim()) }
                        busy = false
                        result.onSuccess { onPaired() }.onFailure { error = mapError(it.message) }
                    }
                },
                enabled = !busy && server.isNotBlank() && code.length >= 6,
                modifier = Modifier.fillMaxWidth(),
            ) {
                if (busy) CircularProgressIndicator(Modifier.padding(end = 8.dp), strokeWidth = 2.dp)
                Text(stringResource(R.string.pair_button))
            }
        }
    }
    Text(stringResource(R.string.pair_hint), fontSize = 13.sp)
}

private fun mapError(code: String?): String = when {
    code == null -> "تعذّر الربط."
    code.contains("invalid_code") -> "رمز الربط غير صحيح."
    code.contains("expired_code") -> "انتهت صلاحية الرمز. أنشئ رمزاً جديداً من لوحة التحكم."
    code.contains("rate_limited") -> "محاولات كثيرة. انتظر قليلاً."
    code.contains("timeout") || code.contains("Unable") || code.contains("resolve") -> "تعذّر الوصول إلى الخادم. تحقق من العنوان والإنترنت."
    else -> "تعذّر الربط: $code"
}
