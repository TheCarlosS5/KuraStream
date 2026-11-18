package com.kurastream.app.feature.auth

import android.provider.Settings
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.animateDpAsState
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.isImeVisible
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.wrapContentHeight
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Text
import androidx.compose.material3.TextFieldColors
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.kurastream.app.R
import coil.compose.AsyncImage
import com.kurastream.app.core.designsystem.theme.KuraColors
import com.kurastream.app.core.designsystem.theme.KuraDimens
import com.kurastream.app.core.designsystem.theme.KuraShapes

private const val REEL_COLUMNS = 4
private const val POSTERS_PER_COLUMN = 6
private val ReelGap = 10.dp
private val SprocketGutter = 12.dp
private val ReelBackground = Color(0xFF0B0D14)

/**
 * Shared layout of the sign-in and sign-up screens, matching the web: the server's own posters
 * running slowly as film reels on top, then the brand, a short line and Iniciar sesión / Registrarse tabs.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun AuthScaffold(
    posters: List<String>,
    isLogin: Boolean,
    onSelectLogin: () -> Unit,
    onSelectRegister: () -> Unit,
    content: @Composable ColumnScope.() -> Unit
) {
    // While typing, the reels fold away so the fields and the button fit above the keyboard.
    val imeVisible = WindowInsets.isImeVisible
    val reelHeight by animateDpAsState(
        targetValue = if (imeVisible) 0.dp else 230.dp,
        animationSpec = tween(durationMillis = 180),
        label = "authReelHeight"
    )
    val statusBarTop = WindowInsets.statusBars.asPaddingValues().calculateTopPadding()

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(KuraColors.Background)
            .imePadding()
    ) {
        Column(
            modifier = Modifier
                .fillMaxSize()
                .verticalScroll(rememberScrollState())
                .navigationBarsPadding()
        ) {
            if (reelHeight > 0.dp) {
                FilmReelHeader(
                    posters = posters,
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(reelHeight)
                )
            } else {
                Spacer(modifier = Modifier.height(statusBarTop + KuraDimens.Space4))
            }

            Column(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = KuraDimens.Space5)
                    .padding(bottom = KuraDimens.Space8)
            ) {
                AuthBrand()

                Spacer(modifier = Modifier.height(KuraDimens.Space2))

                Text(
                    text = "Tu biblioteca de anime, en casa y para toda la familia.",
                    style = MaterialTheme.typography.bodyMedium,
                    color = KuraColors.TextSecondary
                )

                Spacer(modifier = Modifier.height(KuraDimens.Space6))

                AuthTabs(
                    isLogin = isLogin,
                    onSelectLogin = onSelectLogin,
                    onSelectRegister = onSelectRegister
                )

                Spacer(modifier = Modifier.height(KuraDimens.Space6))

                content()
            }
        }
    }
}

/** Text field colours shared by the sign-in and sign-up forms. */
@Composable
fun authFieldColors(): TextFieldColors = OutlinedTextFieldDefaults.colors(
    focusedBorderColor = KuraColors.Primary,
    unfocusedBorderColor = KuraColors.Border,
    focusedTextColor = KuraColors.TextMain,
    unfocusedTextColor = KuraColors.TextMain,
    focusedContainerColor = KuraColors.Surface,
    unfocusedContainerColor = KuraColors.Surface,
    focusedLabelColor = KuraColors.Primary,
    unfocusedLabelColor = KuraColors.TextMuted,
    cursorColor = KuraColors.Primary
)

@Composable
private fun AuthBrand() {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Image(
            painter = painterResource(id = R.drawable.ic_brand_ks),
            contentDescription = null,
            modifier = Modifier
                .size(40.dp)
                .clip(KuraShapes.Control)
        )
        Spacer(modifier = Modifier.width(KuraDimens.Space3))
        Text(
            text = buildAnnotatedString {
                withStyle(SpanStyle(color = KuraColors.TextMain)) {
                    append("Kura")
                }
                withStyle(SpanStyle(color = KuraColors.Primary)) {
                    append("Stream")
                }
            },
            fontSize = 26.sp,
            fontWeight = FontWeight.ExtraBold,
            letterSpacing = (-0.5).sp
        )
    }
}

@Composable
private fun AuthTabs(
    isLogin: Boolean,
    onSelectLogin: () -> Unit,
    onSelectRegister: () -> Unit
) {
    Column {
        Row(modifier = Modifier.fillMaxWidth()) {
            AuthTab(
                label = "Iniciar sesión",
                selected = isLogin,
                onClick = onSelectLogin,
                modifier = Modifier.weight(1f)
            )
            AuthTab(
                label = "Registrarse",
                selected = !isLogin,
                onClick = onSelectRegister,
                modifier = Modifier.weight(1f)
            )
        }
        Box(
            modifier = Modifier
                .fillMaxWidth()
                .height(1.dp)
                .background(KuraColors.Border)
        )
    }
}

@Composable
private fun AuthTab(
    label: String,
    selected: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier
) {
    Column(
        modifier = modifier
            .clickable(enabled = !selected, role = Role.Tab, onClick = onClick)
            .semantics { this.selected = selected },
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Text(
            text = label,
            style = MaterialTheme.typography.titleSmall,
            fontWeight = if (selected) FontWeight.Bold else FontWeight.Medium,
            color = if (selected) KuraColors.TextMain else KuraColors.TextMuted,
            modifier = Modifier.padding(vertical = KuraDimens.Space3)
        )
        Box(
            modifier = Modifier
                .fillMaxWidth()
                .height(2.dp)
                .background(if (selected) KuraColors.Primary else Color.Transparent)
        )
    }
}

/**
 * Columns of posters drifting vertically (alternate directions) between sprocket holes, like strips
 * of film. Still when the system has animations turned off.
 */
@Composable
private fun FilmReelHeader(
    posters: List<String>,
    modifier: Modifier = Modifier
) {
    val context = LocalContext.current
    val animationsEnabled = remember {
        Settings.Global.getFloat(context.contentResolver, Settings.Global.ANIMATOR_DURATION_SCALE, 1f) > 0f
    }
    val transition = rememberInfiniteTransition(label = "filmReel")
    val progress by transition.animateFloat(
        initialValue = 0f,
        targetValue = if (animationsEnabled) 1f else 0f,
        animationSpec = infiniteRepeatable(
            animation = tween(durationMillis = 90_000, easing = LinearEasing),
            repeatMode = RepeatMode.Restart
        ),
        label = "filmReelProgress"
    )

    BoxWithConstraints(
        modifier = modifier
            .background(ReelBackground)
            .clipToBounds()
    ) {
        val columnWidth = maxWidth / REEL_COLUMNS
        val posterWidth = columnWidth - SprocketGutter * 2
        val posterHeight = posterWidth * 1.5f
        val runHeightPx = with(LocalDensity.current) { ((posterHeight + ReelGap) * POSTERS_PER_COLUMN).toPx() }

        Row(modifier = Modifier.fillMaxSize()) {
            repeat(REEL_COLUMNS) { column ->
                // Even columns run up, odd ones down; the run is drawn twice so the loop has no seam.
                val shift = if (column % 2 == 0) progress else 1f - progress
                Box(
                    modifier = Modifier
                        .width(columnWidth)
                        .fillMaxHeight()
                        .clipToBounds()
                ) {
                    SprocketHoles(modifier = Modifier.fillMaxSize())
                    Column(
                        modifier = Modifier
                            .padding(horizontal = SprocketGutter)
                            .wrapContentHeight(align = Alignment.Top, unbounded = true)
                            .offset { IntOffset(0, -(shift * runHeightPx).toInt()) },
                        verticalArrangement = Arrangement.spacedBy(ReelGap)
                    ) {
                        repeat(POSTERS_PER_COLUMN * 2) { index ->
                            val poster = if (posters.isEmpty()) {
                                null
                            } else {
                                posters[(column * 3 + index % POSTERS_PER_COLUMN) % posters.size]
                            }
                            ReelFrame(
                                poster = poster,
                                modifier = Modifier.width(posterWidth)
                            )
                        }
                    }
                }
            }
        }

        // Fade into the page so the brand below reads as part of the same surface; the darker top
        // keeps the status bar icons readable over the posters.
        Box(
            modifier = Modifier
                .fillMaxSize()
                .background(
                    Brush.verticalGradient(
                        0f to Color.Black.copy(alpha = 0.55f),
                        0.18f to Color.Transparent,
                        0.55f to KuraColors.Background.copy(alpha = 0.35f),
                        1f to KuraColors.Background
                    )
                )
        )
    }
}

@Composable
private fun ReelFrame(
    poster: String?,
    modifier: Modifier = Modifier
) {
    // A missing poster stays an empty frame: an error icon in every slot would look broken.
    Box(
        modifier = modifier
            .aspectRatio(2f / 3f)
            .clip(KuraShapes.Small)
            .background(KuraColors.SurfaceRaised)
    ) {
        if (poster != null) {
            AsyncImage(
                model = poster,
                contentDescription = null,
                contentScale = ContentScale.Crop,
                modifier = Modifier.fillMaxSize()
            )
        }
    }
}

@Composable
private fun SprocketHoles(modifier: Modifier = Modifier) {
    Canvas(modifier = modifier) {
        val holeWidth = 6.dp.toPx()
        val holeHeight = 8.dp.toPx()
        val step = 20.dp.toPx()
        val inset = 3.dp.toPx()
        val color = Color.White.copy(alpha = 0.10f)
        var y = 0f
        while (y < size.height) {
            drawRect(color, topLeft = Offset(inset, y), size = Size(holeWidth, holeHeight))
            drawRect(color, topLeft = Offset(size.width - inset - holeWidth, y), size = Size(holeWidth, holeHeight))
            y += step
        }
        // Thin divider between strips
        drawRect(Color.Black, topLeft = Offset(size.width - 1f, 0f), size = Size(1f, size.height))
    }
}
