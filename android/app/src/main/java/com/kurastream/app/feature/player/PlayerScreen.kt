package com.kurastream.app.feature.player

import androidx.compose.animation.core.animateDpAsState
import androidx.compose.animation.core.tween
import android.app.Activity
import android.app.PictureInPictureParams
import android.util.Rational
import androidx.activity.ComponentActivity
import androidx.core.app.PictureInPictureModeChangedInfo
import androidx.core.util.Consumer
import androidx.lifecycle.Lifecycle
import androidx.media3.common.Player
import android.content.Context
import android.content.pm.ActivityInfo
import android.media.AudioManager
import android.os.Build
import android.provider.Settings
import android.view.ViewGroup
import android.widget.FrameLayout
import androidx.annotation.OptIn
import androidx.compose.animation.*
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import com.kurastream.app.core.model.Episode
import com.kurastream.app.core.network.ServerUrlResolver
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.media3.ui.SubtitleView
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.*
import androidx.compose.material.icons.filled.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChange
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.ui.text.input.ImeAction
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.compose.LocalLifecycleOwner
import com.kurastream.app.core.model.Chapter
import com.kurastream.app.core.model.PartyMessage
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.media3.common.util.UnstableApi
import androidx.media3.ui.AspectRatioFrameLayout
import androidx.media3.ui.PlayerView
import com.kurastream.app.R
import com.kurastream.app.core.designsystem.component.*
import com.kurastream.app.core.designsystem.theme.*
import com.kurastream.app.core.player.PipController
import com.kurastream.app.core.player.VideoFitMode
import com.kurastream.app.core.player.PlayerOrientationManager
import com.kurastream.app.core.player.TrackLabel
import com.kurastream.app.core.player.TrackLabels
import com.kurastream.app.core.player.PlayerDpadKeyHandler
import com.kurastream.app.core.player.PlayerKeyAction
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.foundation.focusable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import kotlinx.coroutines.Job
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlin.math.abs

@OptIn(UnstableApi::class)
@Composable
fun PlayerScreen(
    viewModel: PlayerViewModel,
    onNavigateBack: () -> Unit,
    onNavigateToNextEpisode: (String) -> Unit
) {
    val state by viewModel.playerState.collectAsState()
    val context = LocalContext.current
    val view = LocalView.current

    var showTracksSheet by remember { mutableStateOf(false) }
    var showSpeedSheet by remember { mutableStateOf(false) }
    var showCreatePartyDialog by remember { mutableStateOf(false) }
    var showPartyInfoDialog by remember { mutableStateOf(false) }
    var showEpisodesPanel by remember { mutableStateOf(false) }
    var showPartyChat by remember { mutableStateOf(false) }
    var partyRoomNameInput by remember { mutableStateOf("") }
    var showSleepTimerSheet by remember { mutableStateOf(false) }
    var showFileInfo by remember { mutableStateOf(false) }

    val rootFocusRequester = remember { FocusRequester() }
    val playPauseFocusRequester = remember { FocusRequester() }

    val hasActiveOverlay = showSleepTimerSheet ||
        showEpisodesPanel ||
        showTracksSheet ||
        showSpeedSheet ||
        showPartyChat ||
        showCreatePartyDialog ||
        showPartyInfoDialog ||
        showFileInfo

    fun dismissTopOverlay(): Boolean {
        return when {
            showFileInfo -> { showFileInfo = false; true }
            showSleepTimerSheet -> { showSleepTimerSheet = false; true }
            showEpisodesPanel -> { showEpisodesPanel = false; true }
            showTracksSheet -> { showTracksSheet = false; true }
            showSpeedSheet -> { showSpeedSheet = false; true }
            showPartyChat -> { showPartyChat = false; true }
            showCreatePartyDialog -> { showCreatePartyDialog = false; true }
            showPartyInfoDialog -> { showPartyInfoDialog = false; true }
            else -> false
        }
    }

    BackHandler(enabled = hasActiveOverlay) {
        dismissTopOverlay()
    }
    BackHandler(enabled = !hasActiveOverlay && state.controlsVisible && !state.controlsLocked) {
        viewModel.hideControls()
    }

    LaunchedEffect(state.controlsVisible, hasActiveOverlay) {
        if (hasActiveOverlay) return@LaunchedEffect
        if (state.controlsVisible) {
            delay(50)
            try {
                playPauseFocusRequester.requestFocus()
            } catch (_: Exception) {}
        } else {
            try {
                rootFocusRequester.requestFocus()
            } catch (_: Exception) {}
        }
    }

    LaunchedEffect(Unit) {
        try {
            if (state.controlsVisible) {
                playPauseFocusRequester.requestFocus()
            } else {
                rootFocusRequester.requestFocus()
            }
        } catch (_: Exception) {}
    }

    LaunchedEffect(showPartyChat) { viewModel.setPartyChatOpen(showPartyChat) }
    LaunchedEffect(state.isWatchPartyActive) { if (!state.isWatchPartyActive) showPartyChat = false }

    // Leaving the app mid-episode: write the exact position (the periodic save lags up to 10 s).
    val lifecycleOwner = LocalLifecycleOwner.current
    DisposableEffect(lifecycleOwner) {
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_STOP) viewModel.onAppBackgrounded()
        }
        lifecycleOwner.lifecycle.addObserver(observer)
        onDispose { lifecycleOwner.lifecycle.removeObserver(observer) }
    }

    // "Reanudado en…" notice disappears on its own
    LaunchedEffect(state.resumedFromSeconds) {
        if (state.resumedFromSeconds != null) {
            delay(8000)
            viewModel.dismissResumeNotice()
        }
    }

    // Navigation events from PlayerViewModel (e.g. next episode auto-advance)
    LaunchedEffect(Unit) {
        viewModel.navigationEvents.collect { nextEpisodeId ->
            onNavigateToNextEpisode(nextEpisodeId)
        }
    }

    // Gesture HUD overlay state
    var gestureHudText by remember { mutableStateOf<String?>(null) }
    var gestureHudIcon by remember { mutableStateOf<ImageVector?>(null) }
    // Separate flag so the last text/icon stay rendered while the HUD fades out
    var gestureHudVisible by remember { mutableStateOf(false) }
    val coroutineScope = rememberCoroutineScope()
    var hudDismissJob by remember { mutableStateOf<Job?>(null) }

    fun showGestureHud(text: String, icon: ImageVector) {
        gestureHudText = text
        gestureHudIcon = icon
        gestureHudVisible = true
        hudDismissJob?.cancel()
        hudDismissJob = coroutineScope.launch {
            delay(1200)
            gestureHudVisible = false
        }
    }

    LaunchedEffect(Unit) {
        viewModel.hudMessages.collect { message -> showGestureHud(message, Icons.Default.Info) }
    }

    // Seek ripple on the side of the screen that was tapped (the web player's seek feedback)
    var seekFeedbackForward by remember { mutableStateOf(true) }
    var seekFeedbackLabel by remember { mutableStateOf("") }
    var seekFeedbackVisible by remember { mutableStateOf(false) }
    var seekFeedbackJob by remember { mutableStateOf<Job?>(null) }

    fun showSeekFeedback(forward: Boolean, seconds: Int) {
        seekFeedbackForward = forward
        seekFeedbackLabel = if (forward) "+$seconds s" else "-$seconds s"
        seekFeedbackVisible = true
        seekFeedbackJob?.cancel()
        seekFeedbackJob = coroutineScope.launch {
            delay(550)
            seekFeedbackVisible = false
        }
    }

    // Brightness adjustment helper
    fun adjustBrightness(delta: Float) {
        val activity = context as? Activity ?: return
        val lp = activity.window.attributes
        val current = if (lp.screenBrightness < 0f) {
            try {
                Settings.System.getInt(
                    activity.contentResolver,
                    Settings.System.SCREEN_BRIGHTNESS
                ) / 255f
            } catch (_: Exception) {
                0.5f
            }
        } else {
            lp.screenBrightness
        }
        val newBrightness = (current + delta * 1.5f).coerceIn(0.01f, 1.0f)
        lp.screenBrightness = newBrightness
        activity.window.attributes = lp
        showGestureHud("Brillo: ${(newBrightness * 100).toInt()}%", Icons.Default.BrightnessMedium)
    }

    // Volume adjustment helper
    var volumeAccumulator by remember { mutableFloatStateOf(0f) }
    fun adjustVolume(delta: Float) {
        val audioManager = context.getSystemService(Context.AUDIO_SERVICE) as? AudioManager ?: return
        val maxVol = audioManager.getStreamMaxVolume(AudioManager.STREAM_MUSIC)
        val currentVol = audioManager.getStreamVolume(AudioManager.STREAM_MUSIC)
        volumeAccumulator += delta * 1.5f
        val step = 1f / maxVol.toFloat()
        if (abs(volumeAccumulator) >= step) {
            val steps = (volumeAccumulator / step).toInt()
            val newVol = (currentVol + steps).coerceIn(0, maxVol)
            audioManager.setStreamVolume(AudioManager.STREAM_MUSIC, newVol, 0)
            volumeAccumulator -= steps * step
            val pct = (newVol.toFloat() / maxVol.toFloat() * 100).toInt()
            val icon = if (newVol == 0) Icons.AutoMirrored.Filled.VolumeOff else Icons.AutoMirrored.Filled.VolumeUp
            showGestureHud("Volumen: $pct%", icon)
        }
    }

    // Timeline scrubbing local state
    var isScrubbing by remember { mutableStateOf(false) }
    var scrubPosition by remember { mutableFloatStateOf(0f) }

    // Immersive landscape edge-to-edge (managed globally to handle next-episode navigation)
    DisposableEffect(Unit) {
        val activity = context as? Activity
        PlayerOrientationManager.enterPlayer(activity, view)

        onDispose {
            PlayerOrientationManager.exitPlayer(activity, view)
            // Hand the brightness back to the system: the gesture override must not outlive the player
            activity?.window?.let { w ->
                val lp = w.attributes
                lp.screenBrightness = android.view.WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE
                w.attributes = lp
            }
        }
    }

    // Picture-in-Picture: track the mode so the tiny window shows only video, and let Android 12+
    // enter PiP automatically when the user leaves the app mid-episode.
    var isInPip by remember { mutableStateOf(false) }
    DisposableEffect(context) {
        val activity = context as? ComponentActivity
        val listener = Consumer<PictureInPictureModeChangedInfo> { info ->
            isInPip = info.isInPictureInPictureMode
            // Leaving PiP while the activity is no longer started means the user dismissed the window.
            if (!info.isInPictureInPictureMode &&
                activity?.lifecycle?.currentState?.isAtLeast(Lifecycle.State.STARTED) == false
            ) {
                viewModel.pause()
            }
        }
        activity?.addOnPictureInPictureModeChangedListener(listener)
        onDispose {
            activity?.removeOnPictureInPictureModeChangedListener(listener)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && activity != null && activity.supportsPictureInPicture()) {
                activity.setPictureInPictureParams(PictureInPictureParams.Builder().setAutoEnterEnabled(false).build())
            }
        }
    }
    LaunchedEffect(state.isPlaying) {
        val activity = context as? Activity
        PipController.armed = state.isPlaying
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && activity != null && activity.supportsPictureInPicture()) {
            // Updates the window's buttons too (the play/pause icon follows the state)
            activity.setPictureInPictureParams(PipController.buildParams(activity, state.isPlaying, state.isPlaying))
        }
    }
    DisposableEffect(Unit) {
        // Buttons of the PiP window arrive as broadcasts
        val receiver = object : android.content.BroadcastReceiver() {
            override fun onReceive(c: Context?, intent: android.content.Intent?) {
                when (intent?.action) {
                    PipController.ACTION_BACK -> viewModel.seekRelative(-10f)
                    PipController.ACTION_FORWARD -> viewModel.seekRelative(10f)
                    PipController.ACTION_TOGGLE -> viewModel.togglePlayPause()
                }
            }
        }
        val filter = android.content.IntentFilter().apply {
            addAction(PipController.ACTION_BACK)
            addAction(PipController.ACTION_TOGGLE)
            addAction(PipController.ACTION_FORWARD)
        }
        androidx.core.content.ContextCompat.registerReceiver(context, receiver, filter, androidx.core.content.ContextCompat.RECEIVER_NOT_EXPORTED)
        onDispose {
            PipController.armed = false
            try { context.unregisterReceiver(receiver) } catch (_: IllegalArgumentException) {}
        }
    }

    val player by viewModel.playerFlow.collectAsState()

    if (isInPip) {
        PlayerSurface(
            player = player,
            fitMode = VideoFitMode.FIT,
            keepScreenOn = state.playWhenReady,
            modifier = Modifier
                .fillMaxSize()
                .background(Color.Black)
        )
        return
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(Color.Black)
            .focusRequester(rootFocusRequester)
            .focusable()
            .onPreviewKeyEvent { keyEvent ->
                val nativeEvent = keyEvent.nativeKeyEvent
                val isKeyDown = keyEvent.type == KeyEventType.KeyDown
                val action = PlayerDpadKeyHandler.mapKeyEvent(
                    keyCode = nativeEvent.keyCode,
                    isKeyDown = isKeyDown,
                    controlsVisible = state.controlsVisible,
                    hasActiveOverlay = hasActiveOverlay
                )
                when (action) {
                    is PlayerKeyAction.ShowControls -> {
                        viewModel.showControls()
                        true
                    }
                    is PlayerKeyAction.Seek -> {
                        viewModel.seekDoubleTap(forward = action.forward)
                        showSeekFeedback(action.forward, state.doubleTapSeekSeconds)
                        true
                    }
                    is PlayerKeyAction.TogglePlayPause -> {
                        viewModel.togglePlayPause()
                        true
                    }
                    is PlayerKeyAction.Play -> {
                        viewModel.play()
                        true
                    }
                    is PlayerKeyAction.Pause -> {
                        viewModel.pause()
                        true
                    }
                    is PlayerKeyAction.CloseOverlay -> {
                        dismissTopOverlay()
                        true
                    }
                    is PlayerKeyAction.HideControls -> {
                        viewModel.hideControls()
                        try { rootFocusRequester.requestFocus() } catch (_: Exception) {}
                        true
                    }
                    is PlayerKeyAction.ResetAutoHide -> {
                        viewModel.onUserInteraction()
                        false
                    }
                    is PlayerKeyAction.Exit -> {
                        false
                    }
                    is PlayerKeyAction.None -> false
                }
            }
            .pointerInput(state.controlsLocked) {
                if (state.controlsLocked) {
                    detectTapGestures(
                        onTap = { viewModel.onScreenTap() }
                    )
                    return@pointerInput
                }

                var lastTapTime = 0L
                var lastTapPos = Offset.Zero

                coroutineScope {
                    awaitEachGesture {
                        val down = awaitFirstDown(requireUnconsumed = false)
                        val startPos = down.position
                        val startTime = System.currentTimeMillis()
                        var isVerticalDrag = false
                        var isHolding = false
                        // Set when a control (button, seek bar) handled the pointer: that gesture
                        // must not also count as a screen tap or a hold-for-2x.
                        var handledByChild = false
                        val touchSlop = viewConfiguration.touchSlop

                        val holdJob = launch {
                            delay(450)
                            if (!isVerticalDrag) {
                                isHolding = true
                                viewModel.startTemporary2x()
                            }
                        }

                        while (true) {
                            val event = awaitPointerEvent()
                            val change = event.changes.find { it.id == down.id } ?: break

                            if (change.isConsumed && !isVerticalDrag) {
                                handledByChild = true
                                holdJob.cancel()
                            }

                            if (!change.pressed) {
                                holdJob.cancel()
                                if (isHolding) {
                                    viewModel.stopTemporary2x()
                                } else if (!isVerticalDrag && !handledByChild) {
                                    val duration = System.currentTimeMillis() - startTime
                                    if (duration < 350) {
                                        val timeSinceLast = startTime - lastTapTime
                                        val dist = (startPos - lastTapPos).getDistance()
                                        if (timeSinceLast < 300 && dist < 120f) {
                                            // Double tap detected
                                            lastTapTime = 0L
                                            val sec = state.doubleTapSeekSeconds
                                            if (startPos.x < size.width / 2) {
                                                viewModel.seekDoubleTap(forward = false)
                                                showSeekFeedback(false, sec)
                                            } else {
                                                viewModel.seekDoubleTap(forward = true)
                                                showSeekFeedback(true, sec)
                                            }
                                        } else {
                                            // Single tap candidate
                                            lastTapTime = startTime
                                            lastTapPos = startPos
                                            launch {
                                                delay(300)
                                                if (lastTapTime == startTime) {
                                                    viewModel.onScreenTap()
                                                }
                                            }
                                        }
                                    }
                                }
                                break
                            }

                            val dragY = change.position.y - startPos.y
                            val dragX = change.position.x - startPos.x

                            if (!isVerticalDrag && !handledByChild && abs(dragY) > touchSlop && abs(dragY) > abs(dragX) * 1.3f) {
                                isVerticalDrag = true
                                holdJob.cancel()
                            }

                            if (isVerticalDrag) {
                                val deltaY = change.positionChange().y
                                if (startPos.x < size.width * 0.45f) {
                                    adjustBrightness(-deltaY / size.height)
                                } else if (startPos.x > size.width * 0.55f) {
                                    adjustVolume(-deltaY / size.height)
                                }
                                change.consume()
                            }
                        }
                        holdJob.cancel()
                        if (isHolding) {
                            viewModel.stopTemporary2x()
                        }
                    }
                }
            }
    ) {
        // LAYER 1: SurfaceView / PlayerView via MediaController
        PlayerSurface(
            player = player,
            fitMode = state.videoFitMode,
            keepScreenOn = state.playWhenReady,
            modifier = Modifier.fillMaxSize(),
            subtitleScale = state.subtitleScale
        )

        // LAYER 2: Scrims behind the top and bottom bars, as in the web player (the middle stays clear).
        AnimatedVisibility(
            visible = state.controlsVisible && !state.controlsLocked,
            enter = fadeIn(),
            exit = fadeOut()
        ) {
            Box(modifier = Modifier.fillMaxSize()) {
                Box(
                    modifier = Modifier
                        .align(Alignment.TopCenter)
                        .fillMaxWidth()
                        .height(140.dp)
                        .background(Brush.verticalGradient(listOf(Color.Black.copy(alpha = 0.78f), Color.Transparent)))
                )
                Box(
                    modifier = Modifier
                        .align(Alignment.BottomCenter)
                        .fillMaxWidth()
                        .height(180.dp)
                        .background(Brush.verticalGradient(listOf(Color.Transparent, Color.Black.copy(alpha = 0.9f))))
                )
            }
        }

        // LAYER 3: Controls, laid out like the web player: back + titles on top, round buttons in the
        // middle, the timeline across the bottom and one row of buttons under it.
        AnimatedVisibility(
            visible = state.controlsVisible && !state.controlsLocked,
            enter = fadeIn(),
            exit = fadeOut(),
            modifier = Modifier.fillMaxSize()
        ) {
            Box(modifier = Modifier.fillMaxSize()) {
                // TOP BAR: back and titles
                Row(
                    modifier = Modifier
                        .align(Alignment.TopStart)
                        .fillMaxWidth()
                        .statusBarsPadding()
                        .padding(horizontal = PlayerPad, vertical = KuraDimens.Space3),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    PlayerBarButton(
                        icon = Icons.AutoMirrored.Filled.ArrowBack,
                        contentDescription = "Volver",
                        onClick = {
                            viewModel.saveCurrentProgress()
                            onNavigateBack()
                        }
                    )

                    Spacer(modifier = Modifier.width(KuraDimens.Space3))

                    Column(modifier = Modifier.weight(1f)) {
                        Text(
                            text = state.show?.title ?: "",
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.Bold,
                            color = Color.White,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis
                        )
                        val ep = state.episode
                        if (ep != null) {
                            val epLabel = if (ep.seasonNumber == 0) "Especial ${ep.episodeNumber}" else "T${ep.seasonNumber}:E${ep.episodeNumber}"
                            val partyLabel = when {
                                !state.isWatchPartyActive -> ""
                                state.isPartyHost -> " · Watch Party (anfitrión)"
                                else -> " · Watch Party"
                            }
                            // A movie is just "Película": its season/episode code means nothing.
                            val isMovie = state.show?.mediaType.equals("movie", ignoreCase = true)
                            val subtitle = if (isMovie) "Película" else "$epLabel · ${ep.title.ifBlank { "Episodio ${ep.episodeNumber}" }}"
                            Text(
                                text = "$subtitle$partyLabel",
                                style = MaterialTheme.typography.bodySmall,
                                color = Color.White.copy(alpha = 0.72f),
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis
                            )
                        }
                    }

                    // A running sleep timer stays in sight; everything else lives in the settings menu.
                    if (state.isSleepTimerActive && !state.sleepTimerText.isNullOrBlank()) {
                        Row(
                            verticalAlignment = Alignment.CenterVertically,
                            modifier = Modifier
                                .clip(KuraShapes.Pill)
                                .background(PlayerPanelColor)
                                .clickable { showSleepTimerSheet = true }
                                .padding(horizontal = 12.dp, vertical = 6.dp)
                        ) {
                            Icon(
                                imageVector = Icons.Default.Bedtime,
                                contentDescription = stringResource(R.string.sleep_timer),
                                tint = KuraColors.Primary,
                                modifier = Modifier.size(16.dp)
                            )
                            Spacer(modifier = Modifier.width(6.dp))
                            Text(
                                text = state.sleepTimerText ?: "",
                                style = MaterialTheme.typography.labelMedium,
                                color = Color.White
                            )
                        }
                    }
                }

                // CENTER: -10 s / play-pause / +10 s on dark round buttons (hidden while loading, as on the web)
                val showCenter = !(state.isBuffering && !state.isPlaying) && state.errorMessage == null
                Row(
                    modifier = Modifier
                        .align(Alignment.Center)
                        .graphicsLayer { alpha = if (showCenter) 1f else 0f },
                    horizontalArrangement = Arrangement.spacedBy(48.dp),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    PlayerCenterButton(
                        icon = Icons.Default.Replay10,
                        contentDescription = "Retroceder 10 segundos",
                        size = 58.dp,
                        iconSize = 34.dp,
                        onClick = {
                            viewModel.seekRelative(-10f)
                            showSeekFeedback(false, 10)
                        }
                    )
                    PlayerCenterButton(
                        icon = if (state.isPlaying) Icons.Default.Pause else Icons.Default.PlayArrow,
                        contentDescription = if (state.isPlaying) "Pausar" else "Reproducir",
                        size = 78.dp,
                        iconSize = 44.dp,
                        onClick = viewModel::togglePlayPause,
                        modifier = Modifier.focusRequester(playPauseFocusRequester)
                    )
                    PlayerCenterButton(
                        icon = Icons.Default.Forward10,
                        contentDescription = "Avanzar 10 segundos",
                        size = 58.dp,
                        iconSize = 34.dp,
                        onClick = {
                            viewModel.seekRelative(10f)
                            showSeekFeedback(true, 10)
                        }
                    )
                }

                // BOTTOM: timeline, then one row: playback + time on the left, panels and settings on the right
                Column(
                    modifier = Modifier
                        .align(Alignment.BottomCenter)
                        .fillMaxWidth()
                        .navigationBarsPadding()
                        .padding(horizontal = PlayerPad)
                        .padding(bottom = KuraDimens.Space2)
                ) {
                    val duration = state.durationSeconds.coerceAtLeast(1f)
                    val currentDisplayPos = (if (isScrubbing) scrubPosition else state.absolutePositionSeconds)
                        .coerceIn(0f, duration)
                    // bufferedPercentage is relative to the current stream, which starts at the
                    // transcode offset when the server remuxes from a seek point.
                    val offset = state.streamStartOffsetSeconds.coerceIn(0f, duration)
                    val bufferedPos = offset + (duration - offset) * (state.bufferedPercentage / 100f)

                    ThinSeekBar(
                        position = currentDisplayPos,
                        buffered = bufferedPos,
                        duration = duration,
                        chapters = state.chapters,
                        introStart = state.episode?.introStart,
                        introEnd = state.episode?.introEnd,
                        isDragging = isScrubbing,
                        onScrub = { target ->
                            isScrubbing = true
                            scrubPosition = target
                            viewModel.onUserInteraction()
                        },
                        onScrubFinished = {
                            isScrubbing = false
                            viewModel.seekToAbsolute(scrubPosition)
                        },
                        modifier = Modifier.fillMaxWidth()
                    )

                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            PlayerBarButton(
                                icon = if (state.isPlaying) Icons.Default.Pause else Icons.Default.PlayArrow,
                                contentDescription = if (state.isPlaying) "Pausar" else "Reproducir",
                                onClick = viewModel::togglePlayPause
                            )
                            PlayerBarButton(
                                icon = Icons.Default.Replay10,
                                contentDescription = "Retroceder 10 segundos",
                                onClick = {
                                    viewModel.seekRelative(-10f)
                                    showSeekFeedback(false, 10)
                                }
                            )
                            PlayerBarButton(
                                icon = Icons.Default.Forward10,
                                contentDescription = "Avanzar 10 segundos",
                                onClick = {
                                    viewModel.seekRelative(10f)
                                    showSeekFeedback(true, 10)
                                }
                            )
                            Spacer(modifier = Modifier.width(KuraDimens.Space2))
                            Text(
                                text = formatTime(currentDisplayPos),
                                style = MaterialTheme.typography.bodyMedium,
                                fontWeight = FontWeight.Medium,
                                color = Color.White
                            )
                            Text(
                                text = "  /  ${formatTime(duration)}",
                                style = MaterialTheme.typography.bodyMedium,
                                fontWeight = FontWeight.Medium,
                                color = Color.White.copy(alpha = 0.65f)
                            )
                        }

                        Row(verticalAlignment = Alignment.CenterVertically) {
                            if (state.nextEpisode != null && (!state.isWatchPartyActive || state.isPartyHost)) {
                                PlayerBarButton(
                                    icon = Icons.Default.SkipNext,
                                    contentDescription = "Siguiente episodio",
                                    label = "Siguiente",
                                    onClick = { viewModel.playNextEpisode() }
                                )
                            }
                            if (state.showEpisodes.size > 1) {
                                PlayerBarButton(
                                    icon = Icons.Default.VideoLibrary,
                                    contentDescription = "Episodios",
                                    onClick = {
                                        viewModel.loadEpisodeProgress()
                                        showEpisodesPanel = true
                                    }
                                )
                            }
                            PlayerBarButton(
                                icon = Icons.Default.Subtitles,
                                contentDescription = "Audio y subtítulos",
                                onClick = { showTracksSheet = true }
                            )
                            PlayerBarButton(
                                icon = Icons.Default.Settings,
                                contentDescription = "Ajustes de reproducción",
                                onClick = { showSpeedSheet = true }
                            )
                            // Watch Party: mint with a live dot while a room is active; inside a room it
                            // opens the chat (with an unread count), like the web sidebar.
                            PlayerBarButton(
                                icon = Icons.Default.Group,
                                contentDescription = if (state.isWatchPartyActive) "Watch Party activa" else "Watch Party",
                                tint = if (state.isWatchPartyActive) KuraColors.Secondary else Color.White,
                                badge = when {
                                    !state.isWatchPartyActive -> null
                                    state.partyUnreadCount > 9 -> "9+"
                                    state.partyUnreadCount > 0 -> state.partyUnreadCount.toString()
                                    else -> ""
                                },
                                onClick = {
                                    if (state.isWatchPartyActive) {
                                        showPartyChat = true
                                    } else {
                                        partyRoomNameInput = state.show?.let { show ->
                                            if (show.mediaType.equals("movie", ignoreCase = true)) {
                                                show.title
                                            } else {
                                                "${show.title} - T${state.episode?.seasonNumber}E${state.episode?.episodeNumber}"
                                            }
                                        } ?: "Watch Party"
                                        showCreatePartyDialog = true
                                    }
                                }
                            )
                        }
                    }
                }
            }
        }

        // Skip intro / credits / next episode: shown whether or not the controls are, as on the web
        val skipLabel: String? = when {
            state.controlsLocked || state.endScreenVisible || state.errorMessage != null -> null
            !state.canControlPlayback -> null
            state.isInIntro -> SKIP_INTRO_LABEL
            state.isInCredits -> SKIP_CREDITS_LABEL
            state.isInOutro && state.nextEpisode != null && !state.upNextVisible &&
                (!state.isWatchPartyActive || state.isPartyHost) -> SKIP_NEXT_LABEL
            else -> null
        }
        // The last label stays rendered while the button fades out
        var shownSkipLabel by remember { mutableStateOf(skipLabel ?: SKIP_INTRO_LABEL) }
        if (skipLabel != null && skipLabel != shownSkipLabel) shownSkipLabel = skipLabel
        val overlayBottom by animateDpAsState(
            targetValue = if (state.controlsVisible && !state.controlsLocked) 96.dp else KuraDimens.Space5,
            label = "overlayBottom"
        )
        AnimatedVisibility(
            visible = skipLabel != null && !showEpisodesPanel && !showPartyChat,
            enter = fadeIn(),
            exit = fadeOut(),
            modifier = Modifier
                .align(Alignment.BottomEnd)
                .navigationBarsPadding()
                .padding(end = PlayerPad, bottom = overlayBottom)
        ) {
            run {
                val label = shownSkipLabel
                Row(
                    modifier = Modifier
                        .clip(KuraShapes.Card)
                        .background(Color(0xC70A0D14))
                        .border(1.dp, Color.White.copy(alpha = 0.55f), KuraShapes.Card)
                        .clickable {
                            when (label) {
                                SKIP_INTRO_LABEL -> viewModel.skipIntro()
                                SKIP_CREDITS_LABEL -> viewModel.skipCredits()
                                else -> viewModel.playNextEpisode()
                            }
                        }
                        .padding(horizontal = 22.dp, vertical = 12.dp),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Icon(
                        imageVector = Icons.Default.SkipNext,
                        contentDescription = null,
                        tint = Color.White,
                        modifier = Modifier.size(18.dp)
                    )
                    Text(
                        text = label,
                        style = MaterialTheme.typography.titleSmall,
                        fontWeight = FontWeight.Bold,
                        color = Color.White
                    )
                }
            }
        }

        // Resume notice with a one-tap "start over" (bottom left, as on the web)
        AnimatedVisibility(
            visible = state.resumedFromSeconds != null && !showEpisodesPanel && !showPartyChat,
            enter = fadeIn() + slideInVertically { it / 2 },
            exit = fadeOut(),
            modifier = Modifier
                .align(Alignment.BottomStart)
                .navigationBarsPadding()
                .padding(start = PlayerPad, bottom = overlayBottom)
        ) {
            Row(
                modifier = Modifier
                    .clip(KuraShapes.Card)
                    .background(PlayerPanelColor)
                    .border(1.dp, Color.White.copy(alpha = 0.08f), KuraShapes.Card)
                    .padding(start = 14.dp, end = 12.dp, top = 10.dp, bottom = 10.dp),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(10.dp)
            ) {
                Icon(
                    imageVector = Icons.Default.History,
                    contentDescription = null,
                    tint = KuraColors.Primary,
                    modifier = Modifier.size(18.dp)
                )
                Text(
                    text = "Continuando desde ${formatTime(state.resumedFromSeconds ?: 0f)}",
                    style = MaterialTheme.typography.bodySmall,
                    color = Color.White
                )
                Text(
                    text = "Empezar desde el principio",
                    style = MaterialTheme.typography.labelMedium,
                    fontWeight = FontWeight.SemiBold,
                    color = Color.White,
                    modifier = Modifier
                        .clip(KuraShapes.Control)
                        .background(Color.White.copy(alpha = 0.1f))
                        .clickable(onClick = viewModel::restartFromBeginning)
                        .padding(horizontal = 10.dp, vertical = 6.dp)
                )
            }
        }

        AnimatedVisibility(
            visible = showEpisodesPanel,
            enter = fadeIn() + slideInHorizontally { it / 3 },
            exit = fadeOut() + slideOutHorizontally { it / 3 },
            modifier = Modifier.fillMaxSize()
        ) {
            EpisodesPanel(
                episodes = state.showEpisodes,
                currentEpisodeId = viewModel.episodeId,
                progress = state.episodeProgress,
                completed = state.episodeCompleted,
                baseUrl = state.mediaBaseUrl,
                onSelect = { ep ->
                    showEpisodesPanel = false
                    viewModel.playEpisode(ep.id)
                },
                onDismiss = { showEpisodesPanel = false }
            )
        }

        AnimatedVisibility(
            visible = showPartyChat && state.isWatchPartyActive,
            enter = fadeIn() + slideInHorizontally { it / 3 },
            exit = fadeOut() + slideOutHorizontally { it / 3 },
            modifier = Modifier.fillMaxSize()
        ) {
            PartyChatPanel(
                roomId = state.watchPartyRoomId.orEmpty(),
                isHost = state.isPartyHost,
                canControl = state.canControlPlayback,
                messages = state.partyMessages,
                onSend = viewModel::sendPartyMessage,
                onReaction = viewModel::sendPartyReaction,
                onLeave = {
                    showPartyChat = false
                    showPartyInfoDialog = true
                },
                onDismiss = { showPartyChat = false }
            )
        }

        // End of episode with nothing auto-advancing (same choices as the web end screen)
        AnimatedVisibility(
            visible = state.endScreenVisible && !showEpisodesPanel && !showPartyChat,
            enter = fadeIn(),
            exit = fadeOut(),
            modifier = Modifier.fillMaxSize()
        ) {
            EndScreen(
                title = when {
                    state.nextEpisode != null -> "Has terminado este episodio"
                    state.show?.mediaType.equals("movie", ignoreCase = true) -> "Fin de la película"
                    else -> "Has llegado al final de la serie"
                },
                nextLabel = state.nextEpisode?.let { next ->
                    if (next.seasonNumber == 0) "Especial ${next.episodeNumber}" else "T${next.seasonNumber}:E${next.episodeNumber}"
                }?.takeIf { !state.isWatchPartyActive || state.isPartyHost },
                canReplay = state.canControlPlayback,
                onNext = { viewModel.playNextEpisode() },
                onReplay = viewModel::replayEpisode,
                onBack = {
                    viewModel.saveCurrentProgress()
                    onNavigateBack()
                }
            )
        }

        // Reactions from the room float up on the right edge (the web "flying reactions").
        val lastReaction = state.partyMessages.lastOrNull { it.type == "reaction" }
        val initialReactionId = remember { lastReaction?.id }
        var floatingReaction by remember { mutableStateOf<String?>(null) }
        LaunchedEffect(lastReaction?.id) {
            val reaction = lastReaction ?: return@LaunchedEffect
            if (reaction.id == initialReactionId) return@LaunchedEffect
            floatingReaction = PARTY_REACTIONS.firstOrNull { it.first == reaction.message }?.second
                ?: reaction.message.takeIf { it.length <= 4 }
            delay(1800)
            floatingReaction = null
        }
        AnimatedVisibility(
            visible = floatingReaction != null,
            enter = fadeIn() + slideInVertically { it },
            exit = fadeOut() + slideOutVertically { -it },
            modifier = Modifier
                .align(Alignment.CenterEnd)
                .padding(end = 40.dp)
        ) {
            Text(text = floatingReaction.orEmpty(), fontSize = 44.sp)
        }

        // Lock HUD: When locked, tapping anywhere reveals this unlock button for 3s
        if (state.controlsLocked && state.controlsVisible) {
            Box(
                modifier = Modifier
                    .align(Alignment.TopStart)
                    .statusBarsPadding()
                    .padding(KuraDimens.Space5)
            ) {
                IconButton(
                    onClick = viewModel::toggleLock,
                    modifier = Modifier
                        .size(48.dp)
                        .background(KuraColors.Background.copy(alpha = 0.85f), CircleShape)
                        .border(1.dp, KuraColors.Primary, CircleShape)
                ) {
                    Icon(
                        imageVector = Icons.Default.Lock,
                        contentDescription = "Desbloquear controles",
                        tint = KuraColors.Primary
                    )
                }
            }
        }

        // Fast Forward 2X Temporary Pill
        if (state.playbackSpeed > 1.0f && !state.controlsVisible) {
            Surface(
                modifier = Modifier
                    .align(Alignment.TopCenter)
                    .statusBarsPadding()
                    .padding(top = 16.dp),
                shape = CircleShape,
                color = KuraColors.Primary.copy(alpha = 0.9f)
            ) {
                Row(
                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 6.dp),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(6.dp)
                ) {
                    Icon(
                        imageVector = Icons.Default.FastForward,
                        contentDescription = null,
                        tint = KuraColors.Background,
                        modifier = Modifier.size(16.dp)
                    )
                    Text(
                        text = "${state.playbackSpeed}x",
                        style = MaterialTheme.typography.labelMedium,
                        fontWeight = FontWeight.Bold,
                        color = KuraColors.Background
                    )
                }
            }
        }

        // HUD pill near the top (volume, brightness, notices), as on the web
        AnimatedVisibility(
            visible = gestureHudVisible && gestureHudText != null,
            enter = fadeIn(animationSpec = tween(150)) + slideInVertically(animationSpec = tween(150)) { -it / 4 },
            exit = fadeOut(animationSpec = tween(220)),
            modifier = Modifier
                .align(Alignment.TopCenter)
                .statusBarsPadding()
                .padding(top = 56.dp)
        ) {
            Row(
                modifier = Modifier
                    .clip(KuraShapes.Pill)
                    .background(Color(0xD10A0D14))
                    .padding(horizontal = 18.dp, vertical = 10.dp),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(10.dp)
            ) {
                gestureHudIcon?.let { icon ->
                    Icon(
                        imageVector = icon,
                        contentDescription = null,
                        tint = Color.White,
                        modifier = Modifier.size(22.dp)
                    )
                }
                Text(
                    text = gestureHudText.orEmpty(),
                    style = MaterialTheme.typography.titleSmall,
                    fontWeight = FontWeight.Bold,
                    color = Color.White
                )
            }
        }

        // Seek ripple on the tapped side
        AnimatedVisibility(
            visible = seekFeedbackVisible,
            enter = fadeIn(animationSpec = tween(100)),
            exit = fadeOut(animationSpec = tween(200)),
            modifier = Modifier
                .align(if (seekFeedbackForward) Alignment.CenterEnd else Alignment.CenterStart)
                .fillMaxHeight()
                .fillMaxWidth(0.38f)
        ) {
            Column(
                modifier = Modifier
                    .fillMaxSize()
                    .clip(
                        if (seekFeedbackForward) RoundedCornerShape(topStartPercent = 50, bottomStartPercent = 50)
                        else RoundedCornerShape(topEndPercent = 50, bottomEndPercent = 50)
                    )
                    .background(Color.White.copy(alpha = 0.10f)),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.Center
            ) {
                Icon(
                    imageVector = if (seekFeedbackForward) Icons.Default.FastForward else Icons.Default.FastRewind,
                    contentDescription = null,
                    tint = Color.White,
                    modifier = Modifier.size(30.dp)
                )
                Spacer(modifier = Modifier.height(6.dp))
                Text(
                    text = seekFeedbackLabel,
                    style = MaterialTheme.typography.titleSmall,
                    fontWeight = FontWeight.Bold,
                    color = Color.White
                )
            }
        }

        // Loader
        if (state.isBuffering && !state.isPlaying && state.errorMessage == null) {
            Box(
                modifier = Modifier.fillMaxSize(),
                contentAlignment = Alignment.Center
            ) {
                CircularProgressIndicator(
                    color = KuraColors.Primary,
                    trackColor = Color.White.copy(alpha = 0.18f),
                    strokeWidth = 4.dp,
                    modifier = Modifier.size(58.dp)
                )
            }
        }

        // Error overlay: dimmed picture and a card with retry / back (the web's error card)
        if (state.errorMessage != null) {
            Box(
                modifier = Modifier
                    .fillMaxSize()
                    .background(Color.Black.copy(alpha = 0.72f))
                    .clickable(interactionSource = remember { MutableInteractionSource() }, indication = null, onClick = {}),
                contentAlignment = Alignment.Center
            ) {
                Column(
                    modifier = Modifier
                        .padding(KuraDimens.Space5)
                        .widthIn(max = 460.dp)
                        .clip(KuraShapes.Modal)
                        .background(PlayerPanelColor)
                        .border(1.dp, Color.White.copy(alpha = 0.08f), KuraShapes.Modal)
                        .padding(horizontal = 26.dp, vertical = 20.dp),
                    horizontalAlignment = Alignment.CenterHorizontally
                ) {
                    if (state.isTranscodingBusy) {
                        CircularProgressIndicator(
                            color = KuraColors.Primary,
                            trackColor = Color.White.copy(alpha = 0.18f),
                            strokeWidth = 3.dp,
                            modifier = Modifier.size(36.dp)
                        )
                    } else {
                        Icon(
                            imageVector = Icons.Default.Warning,
                            contentDescription = null,
                            tint = KuraColors.Warning,
                            modifier = Modifier.size(40.dp)
                        )
                    }
                    Spacer(modifier = Modifier.height(KuraDimens.Space2))
                    Text(
                        text = if (state.isTranscodingBusy) "Servidor ocupado" else "Error de reproducción",
                        style = MaterialTheme.typography.titleLarge,
                        fontWeight = FontWeight.Bold,
                        color = Color.White
                    )
                    Spacer(modifier = Modifier.height(KuraDimens.Space2))
                    Text(
                        text = state.errorMessage!!,
                        style = MaterialTheme.typography.bodyMedium,
                        color = Color.White.copy(alpha = 0.72f),
                        textAlign = TextAlign.Center
                    )
                    if (!state.isTranscodingBusy) {
                        Spacer(modifier = Modifier.height(KuraDimens.Space4))
                        Row(horizontalArrangement = Arrangement.spacedBy(KuraDimens.Space3)) {
                            KuraButton(
                                onClick = viewModel::retryPlayback,
                                text = stringResource(R.string.retry),
                                leadingIcon = { Icon(imageVector = Icons.Default.Refresh, contentDescription = null) }
                            )
                            KuraOutlinedButton(
                                onClick = {
                                    viewModel.saveCurrentProgress()
                                    onNavigateBack()
                                },
                                text = "Volver"
                            )
                        }
                    }
                }
            }
        }

        // Up next: thumbnail, title and (with autoplay) a countdown that waits while paused
        val upNext = state.nextEpisode
        AnimatedVisibility(
            visible = state.upNextVisible && upNext != null && !showEpisodesPanel,
            enter = fadeIn() + slideInVertically { it / 3 },
            exit = fadeOut(),
            modifier = Modifier
                .align(Alignment.BottomEnd)
                .navigationBarsPadding()
                .padding(end = PlayerPad, bottom = overlayBottom)
        ) {
            if (upNext != null) {
                UpNextCard(
                    episode = upNext,
                    baseUrl = state.mediaBaseUrl,
                    countdown = state.nextEpisodeCountdown,
                    onPlay = { viewModel.playNextEpisode() },
                    onDismiss = viewModel::cancelNextEpisodeCountdown
                )
            }
        }

        // Audio & subtitles: a centred dialog with two columns that stays open while choosing (web modal)
        if (showTracksSheet) {
            Dialog(
                onDismissRequest = { showTracksSheet = false },
                properties = DialogProperties(usePlatformDefaultWidth = false)
            ) {
                Column(
                    modifier = Modifier
                        .fillMaxWidth(0.86f)
                        .widthIn(max = 720.dp)
                        .fillMaxHeight(0.92f)
                        .clip(KuraShapes.Modal)
                        .background(PlayerPanelColor)
                        .border(1.dp, Color.White.copy(alpha = 0.08f), KuraShapes.Modal)
                ) {
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(start = 20.dp, end = 8.dp, top = 8.dp, bottom = 4.dp),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(
                            text = "Audio y subtítulos",
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.Bold,
                            color = Color.White,
                            modifier = Modifier.weight(1f)
                        )
                        IconButton(onClick = { showTracksSheet = false }) {
                            Icon(imageVector = Icons.Default.Close, contentDescription = "Cerrar", tint = Color.White)
                        }
                    }
                    Row(
                        modifier = Modifier
                            .weight(1f)
                            .fillMaxWidth()
                            .padding(horizontal = 12.dp),
                        horizontalArrangement = Arrangement.spacedBy(12.dp)
                    ) {
                        Column(
                            modifier = Modifier
                                .weight(1f)
                                .verticalScroll(rememberScrollState())
                        ) {
                            PlayerMenuHeader(icon = Icons.AutoMirrored.Filled.VolumeUp, text = "Audio")
                            val audioLabels = TrackLabels.audio(state.availableAudioTracks)
                            state.availableAudioTracks.forEachIndexed { index, _ ->
                                TrackItem(
                                    label = audioLabels[index],
                                    selected = state.selectedAudioTrackIndex == index,
                                    onClick = {
                                        if (state.selectedAudioTrackIndex != index) viewModel.selectAudioTrack(index)
                                    }
                                )
                            }
                        }
                        Column(
                            modifier = Modifier
                                .weight(1f)
                                .verticalScroll(rememberScrollState())
                        ) {
                            PlayerMenuHeader(icon = Icons.Default.Subtitles, text = "Subtítulos")
                            TrackItem(
                                label = TrackLabel(label = stringResource(R.string.subtitles_off), detail = ""),
                                selected = state.selectedSubtitleTrackIndex == -1,
                                onClick = { viewModel.selectSubtitleTrack(-1) }
                            )
                            val subtitleLabels = TrackLabels.subtitles(state.availableSubtitleTracks)
                            state.availableSubtitleTracks.forEachIndexed { index, subTrack ->
                                val rawLabel = subtitleLabels[index]
                                TrackItem(
                                    label = if (subTrack.isBitmap) rawLabel.copy(label = "${rawLabel.label} (no compatible)") else rawLabel,
                                    selected = state.selectedSubtitleTrackIndex == index,
                                    enabled = !subTrack.isBitmap,
                                    onClick = { viewModel.selectSubtitleTrack(index) }
                                )
                            }

                            PlayerMenuHeader(icon = Icons.Default.FormatSize, text = "Tamaño")
                            Row(
                                modifier = Modifier.fillMaxWidth(),
                                horizontalArrangement = Arrangement.spacedBy(6.dp)
                            ) {
                                listOf(0f to "Original", 0.8f to "Pequeño", 1.3f to "Grande", 1.6f to "Muy grande").forEach { (scale, label) ->
                                    PlayerMenuChip(
                                        text = label,
                                        selected = state.subtitleScale == scale,
                                        onClick = { viewModel.setSubtitleScale(scale) },
                                        modifier = Modifier.weight(1f)
                                    )
                                }
                            }
                            Spacer(modifier = Modifier.height(12.dp))
                        }
                    }
                }
            }
        }

        // Settings menu: the web player's "more" menu (speed grid, then a list of extras)
        if (showSpeedSheet) {
            ModalBottomSheet(
                onDismissRequest = { showSpeedSheet = false },
                containerColor = PlayerPanelColor,
                dragHandle = { BottomSheetDefaults.DragHandle(color = Color.White.copy(alpha = 0.25f)) }
            ) {
                Column(
                    modifier = Modifier
                        .fillMaxWidth()
                        .verticalScroll(rememberScrollState())
                        .padding(horizontal = KuraDimens.Space4)
                        .padding(bottom = KuraDimens.Space4)
                ) {
                    PlayerMenuHeader(icon = Icons.Default.Speed, text = "Velocidad")
                    val speedLocked = state.isWatchPartyActive
                    listOf(listOf(0.5f, 0.75f, 1f), listOf(1.25f, 1.5f, 2f)).forEach { rowSpeeds ->
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .padding(bottom = 6.dp),
                            horizontalArrangement = Arrangement.spacedBy(6.dp)
                        ) {
                            rowSpeeds.forEach { speed ->
                                PlayerMenuChip(
                                    text = if (speed == 1f) "Normal" else formatSpeed(speed),
                                    selected = state.playbackSpeed == speed,
                                    enabled = !speedLocked,
                                    onClick = { viewModel.setPlaybackSpeed(speed) },
                                    modifier = Modifier.weight(1f)
                                )
                            }
                        }
                    }
                    if (speedLocked) {
                        Text(
                            text = "La velocidad es fija durante un Watch Party",
                            style = MaterialTheme.typography.labelSmall,
                            color = Color.White.copy(alpha = 0.6f)
                        )
                    }

                    PlayerMenuHeader(icon = Icons.Default.AspectRatio, text = "Pantalla")
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(bottom = 6.dp),
                        horizontalArrangement = Arrangement.spacedBy(6.dp)
                    ) {
                        listOf(
                            VideoFitMode.FIT to "Ajustar",
                            VideoFitMode.ZOOM to "Zoom",
                            VideoFitMode.STRETCH to "Estirar"
                        ).forEach { (mode, label) ->
                            PlayerMenuChip(
                                text = label,
                                selected = state.videoFitMode == mode,
                                onClick = { viewModel.setFitMode(mode) },
                                modifier = Modifier.weight(1f)
                            )
                        }
                    }

                    Box(
                        modifier = Modifier
                            .padding(vertical = 6.dp)
                            .fillMaxWidth()
                            .height(1.dp)
                            .background(Color.White.copy(alpha = 0.08f))
                    )

                    PlayerMenuItem(
                        icon = Icons.Default.Bedtime,
                        text = stringResource(R.string.sleep_timer),
                        trailing = state.sleepTimerText?.takeIf { state.isSleepTimerActive },
                        enabled = !state.isWatchPartyActive,
                        onClick = {
                            showSpeedSheet = false
                            showSleepTimerSheet = true
                        }
                    )
                    PlayerMenuItem(
                        icon = Icons.Default.Lock,
                        text = "Bloquear controles",
                        onClick = {
                            showSpeedSheet = false
                            viewModel.toggleLock()
                        }
                    )
                    val pipActivity = context as? Activity
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && pipActivity != null && pipActivity.supportsPictureInPicture()) {
                        PlayerMenuItem(
                            icon = Icons.Default.PictureInPicture,
                            text = "Ventana flotante",
                            onClick = {
                                showSpeedSheet = false
                                pipActivity.enterPictureInPictureMode(PipController.buildParams(pipActivity, state.isPlaying, false))
                            }
                        )
                    }
                    PlayerMenuItem(
                        icon = Icons.Default.Info,
                        text = "Información técnica",
                        onClick = {
                            showSpeedSheet = false
                            showFileInfo = true
                        }
                    )
                }
            }
        }

        // Technical information (web: "Información técnica")
        if (showFileInfo) {
            val ep = state.episode
            AlertDialog(
                onDismissRequest = { showFileInfo = false },
                containerColor = PlayerPanelColor,
                title = {
                    Text(
                        text = "Información técnica",
                        style = MaterialTheme.typography.titleLarge,
                        fontWeight = FontWeight.Bold,
                        color = Color.White
                    )
                },
                text = {
                    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        val audio = state.availableAudioTracks.getOrNull(state.selectedAudioTrackIndex)
                        listOfNotNull(
                            ep?.resolution?.takeIf { it.isNotBlank() }?.let { "Resolución" to it },
                            ep?.videoCodec?.takeIf { it.isNotBlank() }?.let { "Video" to it.uppercase() },
                            ep?.fps?.takeIf { it > 0f }?.let { "Fotogramas" to "${it.toInt()} fps" },
                            audio?.codec?.takeIf { it.isNotBlank() }?.let { "Audio" to it.uppercase() },
                            ep?.container?.takeIf { it.isNotBlank() }?.let { "Contenedor" to it.uppercase() },
                            ep?.size?.takeIf { it > 0L }?.let { "Tamaño" to formatBytes(it) }
                        ).forEach { (name, value) ->
                            Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                                Text(text = name, style = MaterialTheme.typography.bodyMedium, color = Color.White.copy(alpha = 0.6f))
                                Text(text = value, style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.SemiBold, color = Color.White)
                            }
                        }
                    }
                },
                confirmButton = {
                    TextButton(onClick = { showFileInfo = false }) {
                        Text("Cerrar", color = KuraColors.Primary)
                    }
                }
            )
        }

        // Sleep Timer Bottom Sheet
        if (showSleepTimerSheet) {
            ModalBottomSheet(
                onDismissRequest = { showSleepTimerSheet = false },
                containerColor = KuraColors.Surface,
                dragHandle = { BottomSheetDefaults.DragHandle(color = KuraColors.Border) }
            ) {
                Column(
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(KuraDimens.Space5)
                ) {
                    Text(
                        text = stringResource(R.string.sleep_timer),
                        style = MaterialTheme.typography.titleLarge,
                        color = KuraColors.TextMain,
                        fontWeight = FontWeight.Bold
                    )
                    Spacer(modifier = Modifier.height(KuraDimens.Space3))

                    // 15 minutos
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .clip(KuraShapes.Control)
                            .clickable {
                                viewModel.setSleepTimerMinutes(15)
                                showSleepTimerSheet = false
                            }
                            .padding(vertical = KuraDimens.Space3, horizontal = KuraDimens.Space3),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(
                            text = stringResource(R.string.sleep_timer_15m),
                            style = MaterialTheme.typography.bodyLarge,
                            color = KuraColors.TextMain
                        )
                    }

                    // 30 minutos
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .clip(KuraShapes.Control)
                            .clickable {
                                viewModel.setSleepTimerMinutes(30)
                                showSleepTimerSheet = false
                            }
                            .padding(vertical = KuraDimens.Space3, horizontal = KuraDimens.Space3),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(
                            text = stringResource(R.string.sleep_timer_30m),
                            style = MaterialTheme.typography.bodyLarge,
                            color = KuraColors.TextMain
                        )
                    }

                    // Fin del capítulo
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .clip(KuraShapes.Control)
                            .clickable {
                                viewModel.setSleepTimerEndOfEpisode()
                                showSleepTimerSheet = false
                            }
                            .padding(vertical = KuraDimens.Space3, horizontal = KuraDimens.Space3),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(
                            text = stringResource(R.string.sleep_timer_end_of_episode),
                            style = MaterialTheme.typography.bodyLarge,
                            color = KuraColors.TextMain
                        )
                    }

                    // Cancelar temporizador
                    if (state.isSleepTimerActive) {
                        Spacer(modifier = Modifier.height(KuraDimens.Space2))
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .clip(KuraShapes.Control)
                                .clickable {
                                    viewModel.cancelSleepTimer()
                                    showSleepTimerSheet = false
                                }
                                .padding(vertical = KuraDimens.Space3, horizontal = KuraDimens.Space3),
                            horizontalArrangement = Arrangement.SpaceBetween,
                            verticalAlignment = Alignment.CenterVertically
                        ) {
                            Text(
                                text = stringResource(R.string.sleep_timer_cancel),
                                style = MaterialTheme.typography.bodyLarge,
                                color = KuraColors.Danger
                            )
                        }
                    }
                }
            }
        }

        // Dialog: Create Watch Party
        if (showCreatePartyDialog) {
            AlertDialog(
                onDismissRequest = { showCreatePartyDialog = false },
                containerColor = KuraColors.Surface,
                title = {
                    Text(
                        text = "Crear Watch Party",
                        style = MaterialTheme.typography.titleLarge,
                        fontWeight = FontWeight.Bold,
                        color = KuraColors.TextMain
                    )
                },
                text = {
                    Column {
                        Text(
                            text = "Transmite este episodio sincronizado con tus amigos en tiempo real.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = KuraColors.TextSecondary
                        )
                        Spacer(modifier = Modifier.height(KuraDimens.Space3))
                        OutlinedTextField(
                            value = partyRoomNameInput,
                            onValueChange = { partyRoomNameInput = it },
                            modifier = Modifier.fillMaxWidth(),
                            label = { Text("Nombre de la sala") },
                            singleLine = true,
                            shape = KuraShapes.Control,
                            colors = OutlinedTextFieldDefaults.colors(
                                focusedBorderColor = KuraColors.Secondary,
                                unfocusedBorderColor = KuraColors.Border,
                                focusedTextColor = KuraColors.TextMain,
                                unfocusedTextColor = KuraColors.TextMain,
                                focusedContainerColor = KuraColors.SurfaceRaised,
                                unfocusedContainerColor = KuraColors.SurfaceRaised
                            )
                        )
                    }
                },
                confirmButton = {
                    KuraButton(
                        onClick = {
                            viewModel.createWatchParty(roomName = partyRoomNameInput)
                            showCreatePartyDialog = false
                        },
                        text = "Crear Sala"
                    )
                },
                dismissButton = {
                    TextButton(onClick = { showCreatePartyDialog = false }) {
                        Text("Cancelar", color = KuraColors.TextMuted)
                    }
                }
            )
        }

        // Dialog: Active Watch Party Info / Leave
        if (showPartyInfoDialog) {
            AlertDialog(
                onDismissRequest = { showPartyInfoDialog = false },
                containerColor = KuraColors.Surface,
                title = {
                    Text(
                        text = "Watch Party Activa",
                        style = MaterialTheme.typography.titleLarge,
                        fontWeight = FontWeight.Bold,
                        color = KuraColors.TextMain
                    )
                },
                text = {
                    Column {
                        Text(
                            text = "Estás conectado a la sala:",
                            style = MaterialTheme.typography.bodyMedium,
                            color = KuraColors.TextSecondary
                        )
                        Spacer(modifier = Modifier.height(KuraDimens.Space2))
                        Text(
                            text = state.watchPartyRoomId ?: "Sala Compartida",
                            style = MaterialTheme.typography.titleMedium,
                            fontWeight = FontWeight.Bold,
                            color = KuraColors.Secondary
                        )
                        Spacer(modifier = Modifier.height(KuraDimens.Space2))
                        Text(
                            text = "La reproducción de video se mantiene sincronizada con el anfitrión y participantes de la sala.",
                            style = MaterialTheme.typography.bodySmall,
                            color = KuraColors.TextMuted
                        )
                    }
                },
                confirmButton = {
                    KuraOutlinedButton(
                        onClick = {
                            viewModel.leaveWatchParty()
                            showPartyInfoDialog = false
                        },
                        text = "Abandonar sala"
                    )
                },
                dismissButton = {
                    TextButton(onClick = { showPartyInfoDialog = false }) {
                        Text("Cerrar", color = KuraColors.TextMuted)
                    }
                }
            )
        }
    }
}

/** Video surface bound to the service-hosted player; shared by the full UI and the PiP window. */
@OptIn(UnstableApi::class)
@Composable
private fun PlayerSurface(
    player: Player?,
    fitMode: VideoFitMode,
    keepScreenOn: Boolean,
    modifier: Modifier = Modifier,
    subtitleScale: Float = 0f
) {
    if (player == null) return
    val resizeMode = when (fitMode) {
        VideoFitMode.FIT -> AspectRatioFrameLayout.RESIZE_MODE_FIT
        VideoFitMode.ZOOM -> AspectRatioFrameLayout.RESIZE_MODE_ZOOM
        VideoFitMode.STRETCH -> AspectRatioFrameLayout.RESIZE_MODE_FILL
    }
    AndroidView(
        factory = { ctx ->
            PlayerView(ctx).apply {
                this.player = player
                useController = false
                this.resizeMode = resizeMode
                layoutParams = FrameLayout.LayoutParams(
                    ViewGroup.LayoutParams.MATCH_PARENT,
                    ViewGroup.LayoutParams.MATCH_PARENT
                )
            }
        },
        update = { pv ->
            if (pv.player !== player) pv.player = player
            pv.resizeMode = resizeMode
            // Without this the display times out mid-episode.
            pv.keepScreenOn = keepScreenOn
            pv.subtitleView?.let { subs ->
                if (subtitleScale > 0f) {
                    // A chosen size has to override the per-line sizes ASS files carry.
                    subs.setApplyEmbeddedFontSizes(false)
                    subs.setFractionalTextSize(SubtitleView.DEFAULT_TEXT_SIZE_FRACTION * subtitleScale)
                } else {
                    subs.setApplyEmbeddedFontSizes(true)
                    subs.setUserDefaultTextSize()
                }
            }
        },
        onRelease = { pv -> pv.player = null },
        modifier = modifier
    )
}

/**
 * Netflix-style episode picker that slides in from the right over the video, which keeps playing.
 * Seasons are chips at the top; the current episode is highlighted and cannot be re-selected.
 */
@Composable
private fun EpisodesPanel(
    episodes: List<Episode>,
    currentEpisodeId: String,
    progress: Map<String, Float>,
    completed: Map<String, Boolean>,
    baseUrl: String,
    onSelect: (Episode) -> Unit,
    onDismiss: () -> Unit
) {
    val seasons = remember(episodes) { episodes.map { it.seasonNumber }.distinct().sorted() }
    val currentSeason = episodes.firstOrNull { it.id == currentEpisodeId }?.seasonNumber ?: seasons.firstOrNull() ?: 1
    var selectedSeason by remember(currentSeason) { mutableIntStateOf(currentSeason) }
    val seasonEpisodes = episodes.filter { it.seasonNumber == selectedSeason }
    val listState = rememberLazyListState()

    // Open scrolled to the episode being watched
    LaunchedEffect(selectedSeason) {
        val idx = seasonEpisodes.indexOfFirst { it.id == currentEpisodeId }
        if (idx > 0) listState.scrollToItem(idx)
    }

    Box(modifier = Modifier.fillMaxSize()) {
        Box(
            modifier = Modifier
                .fillMaxSize()
                .background(Color.Black.copy(alpha = 0.55f))
                .clickable(
                    interactionSource = remember { MutableInteractionSource() },
                    indication = null,
                    onClick = onDismiss
                )
        )

        Column(
            modifier = Modifier
                .align(Alignment.CenterEnd)
                .fillMaxHeight()
                .widthIn(max = 420.dp)
                .fillMaxWidth(0.55f)
                .background(KuraColors.Background.copy(alpha = 0.96f))
                // Swallow taps so they don't fall through to the scrim
                .clickable(
                    interactionSource = remember { MutableInteractionSource() },
                    indication = null,
                    onClick = {}
                )
                .statusBarsPadding()
                .navigationBarsPadding()
                .padding(vertical = KuraDimens.Space3)
        ) {
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(start = KuraDimens.Space4, end = KuraDimens.Space1),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Text(
                    text = "Episodios",
                    style = MaterialTheme.typography.titleLarge,
                    color = Color.White,
                    modifier = Modifier.weight(1f)
                )
                IconButton(onClick = onDismiss) {
                    Icon(
                        imageVector = Icons.Default.Close,
                        contentDescription = "Cerrar episodios",
                        tint = Color.White
                    )
                }
            }

            if (seasons.size > 1) {
                LazyRow(
                    horizontalArrangement = Arrangement.spacedBy(KuraDimens.Space2),
                    contentPadding = PaddingValues(horizontal = KuraDimens.Space4),
                    modifier = Modifier.padding(bottom = KuraDimens.Space2)
                ) {
                    items(seasons) { season ->
                        FilterChip(
                            selected = season == selectedSeason,
                            onClick = { selectedSeason = season },
                            label = { Text("Temporada $season") },
                            colors = FilterChipDefaults.filterChipColors(
                                selectedContainerColor = KuraColors.PrimarySoft,
                                selectedLabelColor = KuraColors.Primary,
                                containerColor = KuraColors.SurfaceRaised,
                                labelColor = KuraColors.TextSecondary
                            )
                        )
                    }
                }
            }

            LazyColumn(
                state = listState,
                contentPadding = PaddingValues(horizontal = KuraDimens.Space4, vertical = KuraDimens.Space1),
                verticalArrangement = Arrangement.spacedBy(KuraDimens.Space2),
                modifier = Modifier.weight(1f)
            ) {
                items(seasonEpisodes, key = { it.id }) { ep ->
                    val isCurrent = ep.id == currentEpisodeId
                    val epProgress = progress[ep.id] ?: 0f
                    val isDone = completed[ep.id] == true
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .clip(KuraShapes.Card)
                            .background(if (isCurrent) KuraColors.SurfaceRaised else Color.Transparent)
                            .clickable(enabled = !isCurrent) { onSelect(ep) }
                            .padding(KuraDimens.Space2),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Box(
                            modifier = Modifier
                                .size(width = 112.dp, height = 63.dp)
                                .clip(KuraShapes.Control)
                                .background(KuraColors.SurfaceRaised)
                        ) {
                            KuraAsyncImage(
                                model = ServerUrlResolver.buildMediaUrl(baseUrl, ep.thumbnailPath),
                                contentDescription = ep.title,
                                modifier = Modifier.fillMaxSize()
                            )
                            if (isCurrent) {
                                Box(
                                    modifier = Modifier
                                        .fillMaxSize()
                                        .background(Color.Black.copy(alpha = 0.45f)),
                                    contentAlignment = Alignment.Center
                                ) {
                                    Icon(
                                        imageVector = Icons.Default.GraphicEq,
                                        contentDescription = null,
                                        tint = KuraColors.Primary
                                    )
                                }
                            }
                            if (isDone || (ep.duration > 0 && epProgress > 5f)) {
                                val pct = if (ep.duration > 0) (epProgress / ep.duration).coerceIn(0f, 1f) else 0f
                                Box(
                                    modifier = Modifier
                                        .align(Alignment.BottomStart)
                                        .fillMaxWidth()
                                        .padding(horizontal = 5.dp, vertical = 4.dp)
                                        .height(3.dp)
                                        .clip(KuraShapes.Pill)
                                        .background(Color.White.copy(alpha = 0.3f))
                                ) {
                                    Box(
                                        modifier = Modifier
                                            .fillMaxHeight()
                                            .fillMaxWidth(if (isDone) 1f else pct)
                                            .background(if (isDone) KuraColors.Success else KuraColors.Primary)
                                    )
                                }
                            }
                        }

                        Spacer(modifier = Modifier.width(KuraDimens.Space3))

                        Column(modifier = Modifier.weight(1f)) {
                            Text(
                                text = "${ep.episodeNumber}. ${ep.title.ifBlank { "Episodio ${ep.episodeNumber}" }}",
                                style = MaterialTheme.typography.titleSmall,
                                color = if (isCurrent) KuraColors.Primary else Color.White,
                                maxLines = 2,
                                overflow = TextOverflow.Ellipsis
                            )
                            Spacer(modifier = Modifier.height(2.dp))
                            Text(
                                text = when {
                                    isCurrent -> "Reproduciendo"
                                    isDone -> "Visto"
                                    ep.duration > 0 && epProgress > 5f ->
                                        "Quedan ${((ep.duration - epProgress) / 60f).toInt().coerceAtLeast(1)} min"
                                    ep.duration > 0 -> "${(ep.duration / 60f).toInt().coerceAtLeast(1)} min"
                                    else -> ""
                                },
                                style = MaterialTheme.typography.labelSmall,
                                color = when {
                                    isCurrent -> KuraColors.Primary
                                    isDone -> KuraColors.Success
                                    else -> Color.White.copy(alpha = 0.6f)
                                }
                            )
                        }
                    }
                }
            }
        }
    }
}

/**
 * Netflix-style timeline: 3dp track that thickens slightly while dragging, small thumb. Chapter
 * boundaries are small gaps in the track (like the web ticks) and dragging shows a time bubble
 * with the chapter name above the thumb.
 */
@Composable
private fun ThinSeekBar(
    position: Float,
    buffered: Float,
    duration: Float,
    chapters: List<Chapter>,
    introStart: Float?,
    introEnd: Float?,
    isDragging: Boolean,
    onScrub: (Float) -> Unit,
    onScrubFinished: () -> Unit,
    modifier: Modifier = Modifier
) {
    val trackHeight by animateDpAsState(if (isDragging) 7.dp else 4.dp, label = "seekTrack")
    val thumbSize by animateDpAsState(if (isDragging) 18.dp else 13.dp, label = "seekThumb")
    val played = (position / duration).coerceIn(0f, 1f)
    val bufferedFraction = (buffered / duration).coerceIn(played, 1f)
    var widthPx by remember { mutableFloatStateOf(1f) }
    val toSeconds = { x: Float -> (x / widthPx).coerceIn(0f, 1f) * duration }
    val ticks = remember(chapters, duration) {
        chapters.map { it.start }.filter { it > 1f && it < duration - 1f }.map { it / duration }
    }
    val introRange = if (introStart != null && introEnd != null && introEnd > introStart && duration > 0f) {
        (introStart / duration).coerceIn(0f, 1f) to (introEnd / duration).coerceIn(0f, 1f)
    } else null

    BoxWithConstraints(
        modifier = modifier
            // Tall touch target around a thin visual track
            .height(32.dp)
            .onSizeChanged { widthPx = it.width.toFloat().coerceAtLeast(1f) }
            .pointerInput(duration) {
                detectTapGestures { offset ->
                    onScrub(toSeconds(offset.x))
                    onScrubFinished()
                }
            }
            .pointerInput(duration) {
                detectHorizontalDragGestures(
                    onDragStart = { offset -> onScrub(toSeconds(offset.x)) },
                    onHorizontalDrag = { change, _ ->
                        change.consume()
                        onScrub(toSeconds(change.position.x))
                    },
                    onDragEnd = onScrubFinished,
                    onDragCancel = onScrubFinished
                )
            },
        contentAlignment = Alignment.CenterStart
    ) {
        val trackWidth = maxWidth
        Box(
            modifier = Modifier
                .fillMaxWidth()
                .height(trackHeight)
                .clip(KuraShapes.Pill)
                .background(Color.White.copy(alpha = 0.22f))
        ) {
            Box(
                modifier = Modifier
                    .fillMaxHeight()
                    .fillMaxWidth(bufferedFraction)
                    .background(Color.White.copy(alpha = 0.32f))
            )
            introRange?.let { (start, end) ->
                Box(
                    modifier = Modifier
                        .offset(x = trackWidth * start)
                        .fillMaxHeight()
                        .width(trackWidth * (end - start))
                        .background(KuraColors.Secondary.copy(alpha = 0.35f))
                )
            }
            Box(
                modifier = Modifier
                    .fillMaxHeight()
                    .fillMaxWidth(played)
                    .background(KuraColors.Primary)
            )
            ticks.forEach { fraction ->
                Box(
                    modifier = Modifier
                        .offset(x = trackWidth * fraction - 1.dp)
                        .fillMaxHeight()
                        .width(2.dp)
                        .background(Color.Black.copy(alpha = 0.7f))
                )
            }
        }
        Box(
            modifier = Modifier
                .offset(x = (trackWidth * played) - thumbSize / 2)
                .size(thumbSize)
                .border(3.dp, KuraColors.Primary.copy(alpha = if (isDragging) 0.25f else 0f), CircleShape)
                .padding(if (isDragging) 3.dp else 0.dp)
                .background(KuraColors.Primary, CircleShape)
        )
        if (isDragging) {
            val chapterName = chapters.lastOrNull { it.start <= position }?.title?.takeIf { it.isNotBlank() }
            val bubbleWidth = 120.dp
            val bubbleX = (trackWidth * played - bubbleWidth / 2).coerceIn(0.dp, (trackWidth - bubbleWidth).coerceAtLeast(0.dp))
            Column(
                modifier = Modifier
                    .offset(x = bubbleX, y = (-38).dp)
                    .width(bubbleWidth)
                    .background(KuraColors.Background.copy(alpha = 0.92f), KuraShapes.Control)
                    .border(1.dp, KuraColors.Border, KuraShapes.Control)
                    .padding(horizontal = 8.dp, vertical = 4.dp),
                horizontalAlignment = Alignment.CenterHorizontally
            ) {
                Text(
                    text = formatTime(position),
                    style = MaterialTheme.typography.labelLarge,
                    fontWeight = FontWeight.Bold,
                    color = Color.White
                )
                if (chapterName != null) {
                    Text(
                        text = chapterName,
                        style = MaterialTheme.typography.labelSmall,
                        color = KuraColors.TextSecondary,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
            }
        }
    }
}

/** End of the episode: replay, next episode (when there is one) and back, centred over the video. */
@Composable
private fun EndScreen(
    title: String,
    nextLabel: String?,
    canReplay: Boolean,
    onNext: () -> Unit,
    onReplay: () -> Unit,
    onBack: () -> Unit
) {
    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(Color.Black.copy(alpha = 0.72f))
            .clickable(interactionSource = remember { MutableInteractionSource() }, indication = null, onClick = {}),
        contentAlignment = Alignment.Center
    ) {
        Column(
            horizontalAlignment = Alignment.CenterHorizontally,
            modifier = Modifier
                .padding(KuraDimens.Space5)
                .clip(KuraShapes.Modal)
                .background(PlayerPanelColor)
                .border(1.dp, Color.White.copy(alpha = 0.08f), KuraShapes.Modal)
                .padding(26.dp)
        ) {
            Text(
                text = title,
                style = MaterialTheme.typography.titleLarge,
                fontWeight = FontWeight.Bold,
                color = Color.White
            )
            Spacer(modifier = Modifier.height(KuraDimens.Space5))
            Row(horizontalArrangement = Arrangement.spacedBy(KuraDimens.Space3), verticalAlignment = Alignment.CenterVertically) {
                if (nextLabel != null) {
                    KuraButton(
                        onClick = onNext,
                        text = "Siguiente: $nextLabel",
                        leadingIcon = { Icon(imageVector = Icons.Default.SkipNext, contentDescription = null) }
                    )
                }
                if (canReplay) {
                    KuraOutlinedButton(onClick = onReplay, text = "Volver a ver")
                }
                KuraOutlinedButton(onClick = onBack, text = "Volver a la serie")
            }
        }
    }
}

/**
 * Watch Party chat over the video (the web sidebar, adapted): messages, quick reactions and an
 * input. The video keeps playing behind it.
 */
@Composable
private fun PartyChatPanel(
    roomId: String,
    isHost: Boolean,
    canControl: Boolean,
    messages: List<PartyMessage>,
    onSend: (String) -> Unit,
    onReaction: (String) -> Unit,
    onLeave: () -> Unit,
    onDismiss: () -> Unit
) {
    var input by remember { mutableStateOf("") }
    val listState = rememberLazyListState()
    val visible = remember(messages) { messages.filter { it.type != "reaction" } }
    LaunchedEffect(visible.size) {
        if (visible.isNotEmpty()) listState.animateScrollToItem(visible.lastIndex)
    }
    val submit = {
        if (input.isNotBlank()) {
            onSend(input)
            input = ""
        }
    }

    Box(modifier = Modifier.fillMaxSize()) {
        Box(
            modifier = Modifier
                .fillMaxSize()
                .clickable(interactionSource = remember { MutableInteractionSource() }, indication = null, onClick = onDismiss)
        )
        Column(
            modifier = Modifier
                .align(Alignment.CenterEnd)
                .fillMaxHeight()
                .widthIn(max = 380.dp)
                .fillMaxWidth(0.45f)
                .background(KuraColors.Background.copy(alpha = 0.94f))
                .clickable(interactionSource = remember { MutableInteractionSource() }, indication = null, onClick = {})
                .statusBarsPadding()
                .navigationBarsPadding()
                .imePadding()
                .padding(vertical = KuraDimens.Space2)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth().padding(start = KuraDimens.Space4, end = KuraDimens.Space1),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Column(modifier = Modifier.weight(1f)) {
                    Text("Watch Party", style = MaterialTheme.typography.titleMedium, color = Color.White, fontWeight = FontWeight.Bold)
                    Text(
                        text = buildString {
                            append(roomId)
                            append(if (isHost) " · Anfitrión" else if (canControl) " · Controles compartidos" else " · El anfitrión controla")
                        },
                        style = MaterialTheme.typography.labelSmall,
                        color = KuraColors.Secondary,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
                IconButton(onClick = onLeave) {
                    Icon(Icons.AutoMirrored.Filled.ExitToApp, contentDescription = "Salir de la sala", tint = KuraColors.TextSecondary)
                }
                IconButton(onClick = onDismiss) {
                    Icon(Icons.Default.Close, contentDescription = "Cerrar chat", tint = Color.White)
                }
            }

            LazyColumn(
                state = listState,
                modifier = Modifier.weight(1f).fillMaxWidth(),
                contentPadding = PaddingValues(horizontal = KuraDimens.Space3, vertical = KuraDimens.Space2),
                verticalArrangement = Arrangement.spacedBy(6.dp)
            ) {
                if (visible.isEmpty()) {
                    item {
                        Text(
                            text = "Todavía no hay mensajes. ¡Saluda a la sala!",
                            style = MaterialTheme.typography.bodySmall,
                            color = KuraColors.TextMuted,
                            modifier = Modifier.padding(KuraDimens.Space2)
                        )
                    }
                }
                items(visible, key = { it.id }) { msg ->
                    if (msg.type == "system") {
                        Text(
                            text = msg.message,
                            style = MaterialTheme.typography.labelSmall,
                            color = KuraColors.TextMuted,
                            modifier = Modifier.fillMaxWidth().padding(vertical = 2.dp)
                        )
                    } else {
                        Column(
                            modifier = Modifier
                                .fillMaxWidth()
                                .background(KuraColors.SurfaceRaised, KuraShapes.Control)
                                .padding(horizontal = 10.dp, vertical = 6.dp)
                        ) {
                            Text(msg.username, style = MaterialTheme.typography.labelSmall, color = KuraColors.Primary, fontWeight = FontWeight.Bold)
                            Text(msg.message, style = MaterialTheme.typography.bodySmall, color = KuraColors.TextMain)
                        }
                    }
                }
            }

            Row(
                modifier = Modifier.fillMaxWidth().padding(horizontal = KuraDimens.Space2),
                horizontalArrangement = Arrangement.SpaceEvenly
            ) {
                PARTY_REACTIONS.forEach { (key, emoji) ->
                    TextButton(onClick = { onReaction(key) }, contentPadding = PaddingValues(4.dp)) {
                        Text(emoji, fontSize = 20.sp)
                    }
                }
            }

            Row(
                modifier = Modifier.fillMaxWidth().padding(horizontal = KuraDimens.Space3),
                verticalAlignment = Alignment.CenterVertically
            ) {
                OutlinedTextField(
                    value = input,
                    onValueChange = { input = it.take(500) },
                    modifier = Modifier.weight(1f),
                    placeholder = { Text("Escribe un mensaje…", style = MaterialTheme.typography.bodySmall) },
                    singleLine = true,
                    textStyle = MaterialTheme.typography.bodySmall,
                    shape = KuraShapes.Control,
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Send),
                    keyboardActions = KeyboardActions(onSend = { submit() }),
                    colors = OutlinedTextFieldDefaults.colors(
                        focusedBorderColor = KuraColors.Secondary,
                        unfocusedBorderColor = KuraColors.Border,
                        focusedTextColor = KuraColors.TextMain,
                        unfocusedTextColor = KuraColors.TextMain,
                        focusedContainerColor = KuraColors.SurfaceRaised,
                        unfocusedContainerColor = KuraColors.SurfaceRaised
                    )
                )
                IconButton(onClick = { submit() }, enabled = input.isNotBlank()) {
                    Icon(Icons.AutoMirrored.Filled.Send, contentDescription = "Enviar", tint = if (input.isNotBlank()) KuraColors.Secondary else KuraColors.TextMuted)
                }
            }
        }
    }
}

/** Same reaction keys as the web player (js/modules/party.js REACTION_ICONS). */
private val PARTY_REACTIONS = listOf(
    "flame" to "🔥",
    "heart" to "❤️",
    "smile" to "😄",
    "sparkles" to "✨",
    "thumbs-up" to "👍"
)

private fun formatBytes(bytes: Long): String {
    val gb = bytes / 1_073_741_824.0
    return if (gb >= 1) String.format(java.util.Locale.US, "%.2f GB", gb)
    else String.format(java.util.Locale.US, "%.0f MB", bytes / 1_048_576.0)
}

private const val SKIP_INTRO_LABEL = "Omitir intro"
private const val SKIP_CREDITS_LABEL = "Omitir créditos"
private const val SKIP_NEXT_LABEL = "Siguiente episodio"

/** Side padding of the player chrome (the web's --player-pad). */
private val PlayerPad = 20.dp

/** Panels, menus and cards over the video: the web's rgba(14, 18, 27, 0.97). */
private val PlayerPanelColor = Color(0xF70E121B)

/** A button of the player bars: 44 dp, rounded, icon only or icon + label (the web's .player-btn). */
@Composable
private fun PlayerBarButton(
    icon: ImageVector,
    contentDescription: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    label: String? = null,
    tint: Color = Color.White,
    badge: String? = null
) {
    var isFocused by remember { mutableStateOf(false) }
    val shape = KuraShapes.Card
    Row(
        modifier = modifier
            .defaultMinSize(minWidth = 44.dp)
            .height(44.dp)
            .clip(shape)
            .onFocusChanged { isFocused = it.isFocused }
            .then(
                if (isFocused) {
                    Modifier
                        .background(Color.White.copy(alpha = 0.12f), shape)
                        .border(2.dp, KuraColors.Primary, shape)
                } else {
                    Modifier
                }
            )
            .clickable(onClickLabel = contentDescription, onClick = onClick)
            .padding(horizontal = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.Center
    ) {
        Box {
            Icon(
                imageVector = icon,
                contentDescription = contentDescription,
                tint = tint,
                modifier = Modifier.size(24.dp)
            )
            if (badge != null) {
                if (badge.isEmpty()) {
                    Box(
                        modifier = Modifier
                            .align(Alignment.TopEnd)
                            .offset(x = 3.dp, y = (-3).dp)
                            .size(7.dp)
                            .background(KuraColors.Secondary, CircleShape)
                    )
                } else {
                    Box(
                        modifier = Modifier
                            .align(Alignment.TopEnd)
                            .offset(x = 7.dp, y = (-7).dp)
                            .size(16.dp)
                            .background(KuraColors.Danger, CircleShape),
                        contentAlignment = Alignment.Center
                    ) {
                        Text(text = badge, color = Color.White, fontSize = 9.sp, fontWeight = FontWeight.Bold)
                    }
                }
            }
        }
        if (label != null) {
            Spacer(modifier = Modifier.width(6.dp))
            Text(
                text = label,
                style = MaterialTheme.typography.labelLarge,
                fontWeight = FontWeight.SemiBold,
                color = tint,
                maxLines = 1
            )
        }
    }
}

/** Round, dark button in the middle of the picture (the web's .center-action-btn / .center-skip-btn). */
@Composable
private fun PlayerCenterButton(
    icon: ImageVector,
    contentDescription: String,
    size: androidx.compose.ui.unit.Dp,
    iconSize: androidx.compose.ui.unit.Dp,
    onClick: () -> Unit,
    modifier: Modifier = Modifier
) {
    var isFocused by remember { mutableStateOf(false) }
    Box(
        modifier = modifier
            .size(size)
            .clip(CircleShape)
            .background(Color(0x9E0A0D14), CircleShape)
            .onFocusChanged { isFocused = it.isFocused }
            .then(if (isFocused) Modifier.border(2.dp, KuraColors.Primary, CircleShape) else Modifier)
            .clickable(onClickLabel = contentDescription, onClick = onClick),
        contentAlignment = Alignment.Center
    ) {
        Icon(
            imageVector = icon,
            contentDescription = contentDescription,
            tint = Color.White,
            modifier = Modifier.size(iconSize)
        )
    }
}

/** Small upper-case section title of the player menus. */
@Composable
private fun PlayerMenuHeader(icon: ImageVector, text: String) {
    Row(
        modifier = Modifier.padding(start = 4.dp, top = 10.dp, bottom = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp)
    ) {
        Icon(imageVector = icon, contentDescription = null, tint = Color.White.copy(alpha = 0.6f), modifier = Modifier.size(15.dp))
        Text(
            text = text.uppercase(),
            style = MaterialTheme.typography.labelSmall,
            fontWeight = FontWeight.Bold,
            letterSpacing = 0.8.sp,
            color = Color.White.copy(alpha = 0.6f)
        )
    }
}

/** One option of a menu grid (speed, picture, subtitle size): the web's .speed-opt. */
@Composable
private fun PlayerMenuChip(
    text: String,
    selected: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true
) {
    val shape = KuraShapes.Control
    Box(
        modifier = modifier
            .graphicsLayer { alpha = if (enabled) 1f else 0.4f }
            .clip(shape)
            .background(if (selected) KuraColors.PrimarySoft else Color.White.copy(alpha = 0.05f))
            .border(1.dp, if (selected) KuraColors.Primary else Color.White.copy(alpha = 0.08f), shape)
            .clickable(enabled = enabled, onClick = onClick)
            .padding(horizontal = 4.dp, vertical = 9.dp),
        contentAlignment = Alignment.Center
    ) {
        Text(
            text = text,
            style = MaterialTheme.typography.labelMedium,
            fontWeight = FontWeight.SemiBold,
            color = if (selected) Color.White else Color.White.copy(alpha = 0.85f),
            maxLines = 1,
            overflow = TextOverflow.Ellipsis
        )
    }
}

/** A row of the settings menu: icon, label and an optional value on the right. */
@Composable
private fun PlayerMenuItem(
    icon: ImageVector,
    text: String,
    onClick: () -> Unit,
    trailing: String? = null,
    enabled: Boolean = true
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .graphicsLayer { alpha = if (enabled) 1f else 0.4f }
            .clip(KuraShapes.Control)
            .clickable(enabled = enabled, onClick = onClick)
            .padding(horizontal = 8.dp, vertical = 11.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        Icon(imageVector = icon, contentDescription = null, tint = Color.White.copy(alpha = 0.75f), modifier = Modifier.size(19.dp))
        Text(
            text = text,
            style = MaterialTheme.typography.bodyMedium,
            color = Color.White.copy(alpha = 0.92f),
            modifier = Modifier.weight(1f)
        )
        if (trailing != null) {
            Text(text = trailing, style = MaterialTheme.typography.labelMedium, color = KuraColors.Primary)
        }
    }
}

/** A track of the audio / subtitle lists: a check on the active one, which is tinted (web .track-item). */
@Composable
private fun TrackItem(label: TrackLabel, selected: Boolean, onClick: () -> Unit, enabled: Boolean = true) {
    val shape = KuraShapes.Card
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .padding(bottom = 4.dp)
            .clip(shape)
            .background(if (selected) KuraColors.PrimarySoft else Color.Transparent)
            .clickable(enabled = enabled, onClick = onClick)
            .padding(horizontal = 10.dp, vertical = 9.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(10.dp)
    ) {
        Icon(
            imageVector = Icons.Default.Check,
            contentDescription = null,
            tint = if (selected) KuraColors.Primary else Color.Transparent,
            modifier = Modifier.size(18.dp)
        )
        TrackLabelText(label = label, selected = selected, enabled = enabled)
    }
}

private fun formatSpeed(speed: Float): String {
    return if (speed % 1f == 0f) "${speed.toInt()}x" else "${speed}x"
}

private fun formatTime(seconds: Float): String {
    val totalSec = seconds.toInt().coerceAtLeast(0)
    val hrs = totalSec / 3600
    val mins = (totalSec % 3600) / 60
    val secs = totalSec % 60
    return if (hrs > 0) {
        String.format(java.util.Locale.US, "%d:%02d:%02d", hrs, mins, secs)
    } else {
        String.format(java.util.Locale.US, "%d:%02d", mins, secs)
    }
}

@Composable
private fun TrackLabelText(label: TrackLabel, selected: Boolean, enabled: Boolean = true) {
    Column {
        Text(
            text = label.label,
            style = MaterialTheme.typography.bodyMedium,
            fontWeight = if (selected) FontWeight.SemiBold else FontWeight.Normal,
            color = when {
                !enabled -> KuraColors.TextMuted
                selected -> KuraColors.Primary
                else -> KuraColors.TextMain
            }
        )
        if (label.detail.isNotBlank()) {
            Text(
                text = label.detail,
                style = MaterialTheme.typography.labelSmall,
                color = KuraColors.TextMuted
            )
        }
    }
}

@Composable
private fun UpNextCard(
    episode: Episode,
    baseUrl: String,
    countdown: Int?,
    onPlay: () -> Unit,
    onDismiss: () -> Unit
) {
    Surface(
        modifier = Modifier.widthIn(max = 420.dp),
        shape = KuraShapes.Modal,
        color = KuraColors.Surface.copy(alpha = 0.96f),
        border = BorderStroke(1.dp, KuraColors.BorderStrong),
        tonalElevation = 8.dp
    ) {
        Row(
            modifier = Modifier.padding(KuraDimens.Space3),
            horizontalArrangement = Arrangement.spacedBy(KuraDimens.Space3),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Box(
                modifier = Modifier
                    .width(136.dp)
                    .aspectRatio(16f / 9f)
                    .clip(KuraShapes.Small)
                    .background(Color.Black),
                contentAlignment = Alignment.Center
            ) {
                KuraAsyncImage(
                    model = ServerUrlResolver.buildMediaUrl(baseUrl, episode.thumbnailPath),
                    contentDescription = null,
                    modifier = Modifier.fillMaxSize()
                )
                if (countdown != null) {
                    Box(
                        modifier = Modifier
                            .size(42.dp)
                            .background(KuraColors.Background.copy(alpha = 0.85f), CircleShape),
                        contentAlignment = Alignment.Center
                    ) {
                        CircularProgressIndicator(
                            progress = { 1f - (countdown.coerceIn(0, 10) / 10f) },
                            modifier = Modifier.fillMaxSize(),
                            color = KuraColors.Primary,
                            trackColor = Color.White.copy(alpha = 0.2f),
                            strokeWidth = 3.dp
                        )
                        Text(
                            text = countdown.toString(),
                            style = MaterialTheme.typography.labelLarge,
                            fontWeight = FontWeight.Bold,
                            color = Color.White
                        )
                    }
                }
            }
            Column(modifier = Modifier.weight(1f, fill = false)) {
                Text(
                    text = "SIGUIENTE EPISODIO",
                    style = MaterialTheme.typography.labelSmall,
                    fontWeight = FontWeight.Bold,
                    color = KuraColors.Primary
                )
                Text(
                    text = episode.title.ifBlank { "Episodio ${episode.episodeNumber}" },
                    style = MaterialTheme.typography.titleSmall,
                    fontWeight = FontWeight.SemiBold,
                    color = KuraColors.TextMain,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis
                )
                Text(
                    text = if (episode.seasonNumber == 0) "Especial ${episode.episodeNumber}" else "T${episode.seasonNumber} · E${episode.episodeNumber}",
                    style = MaterialTheme.typography.labelSmall,
                    color = KuraColors.TextMuted
                )
                Spacer(modifier = Modifier.height(KuraDimens.Space2))
                Row(horizontalArrangement = Arrangement.spacedBy(KuraDimens.Space2)) {
                    KuraButton(
                        onClick = onPlay,
                        text = "Ver ahora",
                        leadingIcon = { Icon(imageVector = Icons.Default.PlayArrow, contentDescription = null) }
                    )
                    TextButton(onClick = onDismiss) {
                        Text(if (countdown != null) "Ver créditos" else "Cerrar", color = KuraColors.TextSecondary)
                    }
                }
            }
        }
    }
}

/**
 * Picture-in-picture is a hardware/OS feature: Android Go builds and some tablets do not have it, and calling
 * enterPictureInPictureMode / setPictureInPictureParams there throws (the app closed).
 */
private fun Activity.supportsPictureInPicture(): Boolean =
    packageManager.hasSystemFeature(android.content.pm.PackageManager.FEATURE_PICTURE_IN_PICTURE)
