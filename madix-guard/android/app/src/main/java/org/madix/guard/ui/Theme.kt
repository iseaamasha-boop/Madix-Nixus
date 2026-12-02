package org.madix.guard.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color

private val Blue = Color(0xFF2453D6)
private val BlueLight = Color(0xFF5B86FF)

private val LightColors = lightColorScheme(
    primary = Blue,
    onPrimary = Color.White,
    secondary = Color(0xFF157A46),
    background = Color(0xFFF3F5F9),
    surface = Color.White,
    error = Color(0xFFC62828),
)

private val DarkColors = darkColorScheme(
    primary = BlueLight,
    onPrimary = Color(0xFF0C1220),
    secondary = Color(0xFF4CC38A),
    background = Color(0xFF0C1220),
    surface = Color(0xFF141C2E),
    error = Color(0xFFFF6B6B),
)

@Composable
fun MadixTheme(content: @Composable () -> Unit) {
    MaterialTheme(
        colorScheme = if (isSystemInDarkTheme()) DarkColors else LightColors,
        content = content,
    )
}
