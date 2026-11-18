package com.kurastream.app.core.designsystem.theme

import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Shapes
import androidx.compose.ui.unit.dp

// Same tight corner scale as the web (2/4/6/8): soft pills read dull. Only things that are round
// by nature (play buttons, status dots, scrubber thumb) use Round.
object KuraShapes {
    val Control = RoundedCornerShape(4.dp)
    val Card = RoundedCornerShape(6.dp)
    val Panel = RoundedCornerShape(8.dp)
    val Modal = RoundedCornerShape(8.dp)
    // Chips, tags and badges; the name stays so existing call sites keep working.
    val Pill = RoundedCornerShape(4.dp)
    val Small = RoundedCornerShape(2.dp)
    val Avatar = RoundedCornerShape(6.dp)
    val Round = CircleShape
}

val MaterialShapes = Shapes(
    extraSmall = KuraShapes.Small,
    small = KuraShapes.Control,
    medium = KuraShapes.Card,
    large = KuraShapes.Modal,
    extraLarge = KuraShapes.Modal
)
