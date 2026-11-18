package com.kurastream.app.feature.player

import android.content.Context
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.MimeTypes
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import com.kurastream.app.core.model.*
import com.kurastream.app.core.player.*
import com.kurastream.app.core.network.KuraServer
import com.kurastream.app.core.network.PartyRealtimeEvent
import com.kurastream.app.core.preferences.KuraPreferencesDataSource
import com.kurastream.app.core.preferences.UserSessionPreferences
import com.kurastream.app.core.repository.ActivePartySession
import com.kurastream.app.core.repository.CatalogRepository
import com.kurastream.app.core.repository.HistoryRepository
import com.kurastream.app.core.repository.ProgressIdentity
import com.kurastream.app.core.repository.WatchPartyRepository
import dagger.hilt.android.lifecycle.HiltViewModel
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.*
import javax.inject.Inject
import kotlin.coroutines.resume

@androidx.annotation.OptIn(androidx.media3.common.util.UnstableApi::class)
@HiltViewModel
class PlayerViewModel @Inject constructor(
    savedStateHandle: SavedStateHandle,
    @ApplicationContext private val context: Context,
    private val catalogRepository: CatalogRepository,
    private val historyRepository: HistoryRepository,
    private val preferencesDataSource: KuraPreferencesDataSource,
    private val playbackConnectionManager: PlaybackConnectionManager,
    private val watchPartyRepository: WatchPartyRepository,
    private val partyPlaybackContext: com.kurastream.app.core.player.PartyPlaybackContext,
    private val sleepTimer: SleepTimer
) : ViewModel() {

    val episodeId: String = checkNotNull(savedStateHandle["episodeId"])

    private val _playerState = MutableStateFlow(PlayerState())
    val playerState: StateFlow<PlayerState> = _playerState.asStateFlow()

    private val _navigationEvents = MutableSharedFlow<String>(extraBufferCapacity = 1)
    val navigationEvents: SharedFlow<String> = _navigationEvents.asSharedFlow()

    /** Short notices for the player HUD (e.g. an action the Watch Party does not allow). */
    private val _hudMessages = MutableSharedFlow<String>(extraBufferCapacity = 4)
    val hudMessages: SharedFlow<String> = _hudMessages.asSharedFlow()

    /** Last room state from the host, used to tell a real end of episode from a stale jump. */
    private var lastPartySync: PartySyncEvent? = null
    private var partyChatOpen = false

    private var player: Player? = null
    private var startupJob: Job? = null
    private var hasLoadedStream = false
    private var progressTrackingJob: Job? = null
    private var autoHideControlsJob: Job? = null
    private var nextCountdownJob: Job? = null
    private var retry503Job: Job? = null
    private var hasRetried503: Boolean = false

    private var baseUrl: String = ""
    private var userPreferences = UserSessionPreferences()
    private var hasAppliedCodecFallback = false

    /** The raw file failed on this device once: the rest of the episode goes through the server's remux. */
    private var rawDirectDisabled = false
    private var networkRetries = 0
    private var lastSavedProgress = 0f
    private var speedBeforeTemporary2x: Float? = null

    /** Whether the media item currently loaded is a byte-range direct play (seekable in place). */
    private var currentStreamIsDirect = true

    /** The file is served raw (`?direct=1`), so audio and embedded tracks must be chosen on the player. */
    private var clientSelectsTracks = false
    private var sideloadedSubtitleWanted = false
    private var introAutoSkipped = false
    private var creditsAutoSkipped = false
    private var outroAutoSkipped = false
    private var lastPartySeekAtMs = 0L
    private var lastHostHeartbeatAtMs = 0L
    private var lastReceivedSyncTimestampMs = 0L
    private var lastAppliedSyncTimestampMs = 0L
    private var pendingPartySyncDecision: SyncDecision? = null
    private var pendingPartySyncTimestampMs = 0L
    private var pendingPartySyncJob: Job? = null
    private var isChangingEpisode = false
    private var isCleared = false

    /** Set once the next episode's screen took the shared player over; from then on this one is inert. */
    @Volatile
    private var playbackRevoked = false

    /** Who this playback's progress belongs to, fixed when the screen opens (see HistoryRepository.saveProgress). */
    private var progressIdentity: ProgressIdentity? = null

    /** Remux seeks are coalesced: every one restarts ffmpeg on the server. */
    private var pendingSeekJob: Job? = null
    private var pendingSeekTarget: Float? = null

    /** Waiting for the server to say where a remux will really start (see CatalogRepository.remuxStart). */
    private var remuxStartJob: Job? = null

    /** "Up next" card: shown with the credits (or the last 20 s); dismissed by "Ver créditos". */
    private var upNextDismissed = false

    /** Live player handle for the UI; null until the MediaController connects. */
    val playerFlow: StateFlow<Player?> = playbackConnectionManager.player

    val doubleTapSeekSeconds: Int
        get() = userPreferences.doubleTapSeekSeconds

    private val playerListener = object : Player.Listener {
        override fun onPlaybackStateChanged(playbackState: Int) {
            if (playbackRevoked) return
            when (playbackState) {
                Player.STATE_BUFFERING -> {
                    _playerState.update { it.copy(isBuffering = true) }
                }
                Player.STATE_READY -> {
                    val ep = _playerState.value.episode
                    val duration = if (ep != null && ep.duration > 0) {
                        ep.duration
                    } else {
                        val playerDur = player?.duration ?: 0L
                        (playerDur / 1000f).coerceAtLeast(0f)
                    }
                    hasRetried503 = false
                    networkRetries = 0
                    // Playing again (e.g. after picking another track while waiting): a pending 503
                    // retry would restart the stream that just recovered.
                    retry503Job?.cancel()
                    retry503Job = null
                    _playerState.update {
                        it.copy(isBuffering = false, durationSeconds = duration, isTranscodingBusy = false, retryAfterSeconds = null)
                    }
                    if (pendingPartySyncDecision != null) {
                        val nowMs = System.currentTimeMillis()
                        if (nowMs - lastPartySeekAtMs >= PARTY_SEEK_COOLDOWN_MS) {
                            applyPendingPartySync()
                        }
                    }
                }
                Player.STATE_ENDED -> {
                    if (pendingSeekTarget == null) onPlaybackEnded()
                }
                Player.STATE_IDLE -> {}
            }
        }

        override fun onTracksChanged(tracks: androidx.media3.common.Tracks) {
            if (clientSelectsTracks) applyClientTrackSelection(tracks)
        }

        override fun onIsPlayingChanged(isPlaying: Boolean) {
            if (playbackRevoked) return
            _playerState.update { it.copy(isPlaying = isPlaying) }
            if (isPlaying) {
                startProgressTracker()
                scheduleControlsAutoHide()
            } else {
                stopProgressTracker()
                saveCurrentProgress()
            }
        }

        override fun onPlayerError(error: PlaybackException) {
            if (playbackRevoked || pendingSeekTarget != null) return
            _playerState.value.episode?.let { handlePlaybackError(error, it) }
        }
    }

    init {
        viewModelScope.launch {
            userPreferences = preferencesDataSource.preferencesFlow.first()
            sleepTimer.onProfileChanged(userPreferences.activeProfileId ?: "")
            progressIdentity = ProgressIdentity(
                serverId = userPreferences.activeServerId ?: "",
                username = userPreferences.activeUsername ?: "",
                profileId = userPreferences.activeProfileId ?: ""
            )
            baseUrl = userPreferences.activeServerUrl ?: ""
            _playerState.update {
                it.copy(
                    doubleTapSeekSeconds = userPreferences.doubleTapSeekSeconds,
                    subtitleScale = userPreferences.subtitleScale
                )
            }

            startPlayback()
        }

        viewModelScope.launch {
            historyRepository.screenTimeLimitReached.collect {
                if (playbackRevoked || !hasLoadedStream) return@collect
                player?.pause()
                _hudMessages.tryEmit("Se acabó el tiempo de pantalla de hoy para este perfil")
            }
        }

        // Observe player disconnection
        viewModelScope.launch {
            playbackConnectionManager.player.collect { connectedPlayer ->
                if (connectedPlayer == null && player != null) {
                    player?.removeListener(playerListener)
                    player = null
                    _playerState.update {
                        it.copy(
                            isBuffering = false,
                            errorMessage = "Se perdió la conexión con el reproductor"
                        )
                    }
                }
            }
        }

        // Track active Watch Party session
        viewModelScope.launch {
            watchPartyRepository.activeSession.collect { session ->
                if (session != null) {
                    sleepTimer.clearAutoAdvanceBlock()
                    if (sleepTimer.isActive) sleepTimer.cancel()
                }
                if (session != null && _playerState.value.playbackSpeed != 1f) {
                    // Everyone in a room plays at 1x (same rule as the web); otherwise guests drift.
                    speedBeforeTemporary2x = null
                    setPlaybackSpeed(1f)
                }
                _playerState.update {
                    it.copy(
                        isWatchPartyActive = session != null,
                        watchPartyRoomId = session?.roomId,
                        isPartyHost = session?.isHost == true,
                        canControlPlayback = session == null || session.isHost || session.room?.allowGuestControls == true,
                        partyMessages = if (session == null) emptyList() else it.partyMessages,
                        partyUnreadCount = if (session == null) 0 else it.partyUnreadCount
                    )
                }
            }
        }

        // Handle Watch Party realtime events (Sync, RoomClosed)
        viewModelScope.launch {
            watchPartyRepository.realtimeEvents.collect { event ->
                when (event) {
                    is PartyRealtimeEvent.Sync -> {
                        lastPartySync = event.sync
                        handlePartySync(event.sync)
                    }
                    is PartyRealtimeEvent.MessagesBatch -> appendPartyMessages(event.messages)
                    is PartyRealtimeEvent.Message -> appendPartyMessages(listOf(event.message))
                    is PartyRealtimeEvent.RoomClosed -> {
                        pendingPartySyncJob?.cancel()
                        pendingPartySyncJob = null
                        pendingPartySyncDecision = null
                        partyPlaybackContext.clear()
                        watchPartyRepository.stopListening()
                        watchPartyRepository.setActiveSession(null)
                        _playerState.update {
                            it.copy(
                                isWatchPartyActive = false,
                                watchPartyRoomId = null,
                                errorMessage = "La sala de Watch Party ha sido cerrada por el anfitrión."
                            )
                        }
                    }
                    else -> {}
                }
            }
        }

        // Observe Sleep Timer state
        viewModelScope.launch {
            sleepTimer.state.collect { state ->
                when (state) {
                    is SleepTimerState.Active -> {
                        _playerState.update {
                            it.copy(isSleepTimerActive = true, sleepTimerText = state.label)
                        }
                    }
                    is SleepTimerState.Inactive -> {
                        _playerState.update {
                            it.copy(isSleepTimerActive = false, sleepTimerText = null)
                        }
                    }
                    is SleepTimerState.Expired -> {
                        _playerState.update {
                            it.copy(isSleepTimerActive = false, sleepTimerText = null)
                        }
                    }
                }
            }
        }

        // Periodic ticker for sleep timer expiration check
        viewModelScope.launch {
            while (true) {
                if (watchPartyRepository.activeSession.value != null) {
                    sleepTimer.clearAutoAdvanceBlock()
                    if (sleepTimer.isActive) sleepTimer.cancel()
                } else {
                    val st = sleepTimer.tick()
                    if (st is SleepTimerState.Expired) {
                        onSleepTimerExpired()
                    }
                }
                delay(1000)
            }
        }
    }

    private fun startPlayback() {
        if (startupJob?.isActive == true) return
        startupJob = viewModelScope.launch {
            loadEpisodeAndInitPlayer()
        }
    }

    private suspend fun awaitPlayer(): Player? = suspendCancellableCoroutine { continuation ->
        playbackConnectionManager.getPlayer(
            onError = { error ->
                if (continuation.isActive) {
                    _playerState.update {
                        it.copy(
                            isBuffering = false,
                            errorMessage = "Error al conectar con el reproductor: ${error.message ?: "error de conexión"}"
                        )
                    }
                    continuation.resume(null)
                }
            }
        ) { connected ->
            if (continuation.isActive) continuation.resume(connected)
        }
    }

    private suspend fun loadEpisodeAndInitPlayer(): Unit = coroutineScope {
        sleepTimer.clearAutoAdvanceBlock()
        _playerState.update { it.copy(isBuffering = true, errorMessage = null) }

        // The episode, resume point and MediaController connection can all start independently.
        val controller = async { player ?: awaitPlayer() }
        val episode = async { catalogRepository.getEpisodeDetails(episodeId) }
        val resume = async { loadResumePosition(episode) }
        val showDetail = async {
            val showId = episode.await().getOrNull()?.showId
            if (showId.isNullOrBlank()) null else catalogRepository.getShowDetails(showId).getOrNull()
        }
        val connected = controller.await()
        if (connected == null) {
            episode.cancel()
            resume.cancel()
            showDetail.cancel()
            return@coroutineScope
        }
        val epResult = episode.await()
        if (epResult.isFailure) {
            resume.cancel()
            _playerState.update {
                it.copy(
                    isBuffering = false,
                    errorMessage = "Episodio no encontrado en el servidor: ${epResult.exceptionOrNull()?.message}"
                )
            }
            return@coroutineScope
        }
        val ep = epResult.getOrThrow()
        val detail = showDetail.await()
        val show = detail?.show
        val sortedEpisodes = EpisodeOrder.ordered(detail?.episodes.orEmpty())
        val nextEp = EpisodeOrder.next(sortedEpisodes, episodeId)

        val session = watchPartyRepository.activeSession.value
        val isWatchParty = session != null
        val resumeSeconds = if (isWatchParty) {
            resume.cancel()
            0f
        } else {
            resume.await()
        }
        if (isCleared || playbackRevoked) return@coroutineScope
        if (playerFlow.value !== connected) {
            _playerState.update {
                it.copy(isBuffering = false, errorMessage = "Se perdió la conexión con el reproductor")
            }
            return@coroutineScope
        }
        player = connected

        // Initial tracks: preferred audio language; subtitles only when the audio is not already in
        // the viewer's language (a Spanish dub starts without Spanish subtitles).
        val preferredAudioIdx = StreamResolver.findBestAudioTrack(ep.audioTracks, userPreferences.preferredAudioLanguage)
        val audioLanguage = ep.audioTracks.getOrNull(preferredAudioIdx)
            ?.let { StreamResolver.trackLanguage(it.language, it.title) } ?: "und"
        val preferredSubIdx = StreamResolver.chooseSubtitleTrack(
            ep.subtitleTracks,
            userPreferences.preferredSubtitleLanguage,
            audioLanguage
        )

        _playerState.update {
            it.copy(
                episode = ep,
                show = show,
                durationSeconds = ep.duration,
                selectedAudioTrackIndex = preferredAudioIdx,
                selectedSubtitleTrackIndex = preferredSubIdx,
                availableAudioTracks = ep.audioTracks,
                availableSubtitleTracks = ep.subtitleTracks,
                chapters = ep.chapters,
                nextEpisode = nextEp,
                showEpisodes = sortedEpisodes,
                mediaBaseUrl = baseUrl
            )
        }

        // Guests join where the room is, including the host's pause state.
        val roomSync = watchPartyRepository.lastRoomSync()
            ?.takeIf { session != null && !session.isHost && (it.episodeId.isNullOrBlank() || it.episodeId == episodeId) }
        if (roomSync != null) {
            lastPartySync = roomSync
            val roomAt = WatchPartySyncController.expectedHostPositionSeconds(roomSync, System.currentTimeMillis())
            setupPlayerInstance(ep, roomAt, preferredAudioIdx, preferredSubIdx, initialPlayWhenReady = roomSync.isPlaying)
        } else {
            val effectiveResume = ResumePlaybackRules.calculateInitialResumePosition(resumeSeconds, isWatchParty)
            setupPlayerInstance(ep, effectiveResume, preferredAudioIdx, preferredSubIdx, initialPlayWhenReady = true)
        }
        // Offer "start over" only for a meaningful resume point, and never inside a Watch Party
        // (the room decides the position there).
        if (resumeSeconds >= RESUME_NOTICE_MIN_SECONDS && !isWatchParty) {
            _playerState.update { it.copy(resumedFromSeconds = resumeSeconds) }
        }
    }

    private suspend fun loadResumePosition(episode: Deferred<Result<Episode>>): Float {
        // An unsent local position is newer than the server copy.
        val pendingSeconds = historyRepository.pendingPosition(progressIdentity, episodeId)
        if (pendingSeconds != null) {
            val duration = episode.await().getOrNull()?.duration ?: 0f
            return if (duration > 0f && pendingSeconds >= duration * 0.92f) 0f else pendingSeconds
        }
        val serverProgress = historyRepository.getProgress(episodeId)
        if (serverProgress != null) return if (serverProgress.completed) 0f else serverProgress.progressSeconds
        val cached = historyRepository.getCachedHistory(
            serverId = userPreferences.activeServerId.orEmpty(),
            username = userPreferences.activeUsername.orEmpty(),
            profileId = userPreferences.activeProfileId.orEmpty()
        ).firstOrNull()?.firstOrNull { it.episodeId == episodeId }
        return if (cached == null || cached.completed) 0f else cached.progressSeconds
    }

    /** Remembered across episodes and sessions; 0 restores the subtitle file's own sizes. */
    fun setSubtitleScale(scale: Float) {
        _playerState.update { it.copy(subtitleScale = scale) }
        viewModelScope.launch { preferencesDataSource.setSubtitleScale(scale) }
    }

    fun restartFromBeginning() {
        _playerState.update { it.copy(resumedFromSeconds = null) }
        introAutoSkipped = false
        creditsAutoSkipped = false
        seekToAbsolute(0f)
    }

    fun dismissResumeNotice() {
        _playerState.update { it.copy(resumedFromSeconds = null) }
    }

    /** Loads this show's watch progress for the episode panel. */
    fun loadEpisodeProgress() {
        val showId = _playerState.value.episode?.showId?.takeIf { it.isNotBlank() } ?: return
        viewModelScope.launch {
            val history = historyRepository.refreshHistory(
                serverId = userPreferences.activeServerId ?: "",
                username = userPreferences.activeUsername ?: "",
                profileId = userPreferences.activeProfileId ?: ""
            ).getOrNull()?.filter { it.showId == showId } ?: return@launch
            _playerState.update { state ->
                state.copy(
                    episodeProgress = history.associate { it.episodeId to it.progressSeconds },
                    episodeCompleted = history.associate { it.episodeId to it.completed }
                )
            }
        }
    }

    private fun setupPlayerInstance(
        episode: Episode,
        resumePositionSeconds: Float,
        audioTrackIndex: Int,
        subtitleTrackIndex: Int,
        forceH264: Boolean = false,
        initialPlayWhenReady: Boolean? = null
    ) {
        val p = player ?: return
        // A late load/retry of an episode whose screen was already replaced must not take the player back.
        if (playbackRevoked) return
        playbackConnectionManager.claim(this) { onPlaybackTakenOver() }
        retry503Job?.cancel()
        retry503Job = null
        pendingSeekJob?.cancel()
        pendingSeekJob = null
        pendingSeekTarget = null

        remuxStartJob?.cancel()
        remuxStartJob = null

        val wasPlaying = initialPlayWhenReady ?: (p.playWhenReady && p.playbackState != Player.STATE_ENDED)
        val currentSpeed = _playerState.value.playbackSpeed
        val decoders = if (rawDirectDisabled) RemuxOnlyDecoders else com.kurastream.app.core.player.DeviceVideoDecoders

        val resolved = StreamResolver.resolvePlaybackStream(
            baseUrl = baseUrl,
            episode = episode,
            requestedResumePositionSeconds = resumePositionSeconds,
            selectedAudioTrackIndex = audioTrackIndex,
            forceH264 = forceH264,
            decoders = decoders
        )

        if (!resolved.isDirectPlay && resolved.streamStartOffsetSeconds > 0f && !forceH264) {
            // A remux that does not start at 0: ask where it will really begin before loading it. Until then the
            // target is "where we are" (the tracker ignores the outgoing stream while a seek is pending).
            pendingSeekTarget = resumePositionSeconds
            _playerState.update { it.copy(absolutePositionSeconds = resumePositionSeconds, isBuffering = true) }
            remuxStartJob = viewModelScope.launch {
                val start = withTimeoutOrNull(REMUX_START_TIMEOUT_MS) {
                    catalogRepository.remuxStart(
                        episodeId = episode.id,
                        startSeconds = resumePositionSeconds,
                        audioTrack = StreamResolver.resolveAudioTrackBackendParam(episode, audioTrackIndex),
                        ticket = partyPlaybackContext.streamCapabilityToken.value
                    )
                }
                remuxStartJob = null
                pendingSeekTarget = null
                if (playbackRevoked || isCleared || player !== p) return@launch
                if (start == null) {
                    _playerState.update {
                        it.copy(
                            isBuffering = false,
                            errorMessage = "No se pudo ajustar la posición. Reintenta o procesa y envía el archivo desde la PC."
                        )
                    }
                    return@launch
                }
                val aligned = StreamResolver.resolvePlaybackStream(
                    baseUrl = baseUrl,
                    episode = episode,
                    requestedResumePositionSeconds = resumePositionSeconds,
                    selectedAudioTrackIndex = audioTrackIndex,
                    forceH264 = forceH264,
                    decoders = decoders,
                    remuxStart = start
                )
                loadResolvedStream(p, episode, aligned, audioTrackIndex, subtitleTrackIndex, wasPlaying, currentSpeed)
            }
            return
        }
        loadResolvedStream(p, episode, resolved, audioTrackIndex, subtitleTrackIndex, wasPlaying, currentSpeed)
    }

    private fun loadResolvedStream(
        p: Player,
        episode: Episode,
        resolved: ResolvedStream,
        audioTrackIndex: Int,
        subtitleTrackIndex: Int,
        wasPlaying: Boolean,
        currentSpeed: Float
    ) {
        p.removeListener(playerListener)
        currentStreamIsDirect = resolved.isDirectPlay
        clientSelectsTracks = resolved.clientSelectsTracks
        sideloadedSubtitleWanted = false

        _playerState.update {
            it.copy(
                streamStartOffsetSeconds = resolved.streamStartOffsetSeconds,
                positionSeconds = 0f,
                // A direct stream starts at 0 and seeks: until that seek lands, the target is where "we are".
                // (Reporting 0 here sent a retry, a fallback or a second track change back to the beginning.)
                absolutePositionSeconds = if (resolved.requiresInternalSeek) {
                    resolved.targetSeekPositionSeconds
                } else {
                    resolved.streamStartOffsetSeconds
                },
                isBuffering = true
            )
        }

        val metadata = MediaMetadata.Builder()
            .setTitle(episode.title)
            .setArtist(_playerState.value.show?.title ?: "KuraStream")
            .setAlbumTitle(_playerState.value.show?.title)
            .build()

        val mediaItemBuilder = MediaItem.Builder()
            .setUri(resolved.streamUrl)
            .setMediaMetadata(metadata)

        if (subtitleTrackIndex >= 0 && subtitleTrackIndex < episode.subtitleTracks.size) {
            val subTrack = episode.subtitleTracks[subtitleTrackIndex]
            if (subTrack.isBitmap) {
                _hudMessages.tryEmit("Subtítulos no compatibles")
                _playerState.update { it.copy(selectedSubtitleTrackIndex = -1) }
            } else {
                // /api/subtitles converts every track (embedded, SRT, VTT) to ASS, so the MIME type is
                // always SSA regardless of the source format.
                val subUrl = com.kurastream.app.core.network.ServerUrlResolver.buildSubtitleUrl(
                    baseUrl = baseUrl,
                    episodeId = episode.id,
                    trackIndex = StreamResolver.resolveSubtitleTrackBackendParam(episode, subtitleTrackIndex),
                    startSeconds = resolved.streamStartOffsetSeconds
                )
                sideloadedSubtitleWanted = true
                val subConfig = MediaItem.SubtitleConfiguration.Builder(android.net.Uri.parse(subUrl))
                    .setId(SIDELOADED_SUBTITLE_ID)
                    .setMimeType(MimeTypes.TEXT_SSA)
                    .setLanguage(subTrack.language)
                    .setSelectionFlags(androidx.media3.common.C.SELECTION_FLAG_DEFAULT)
                    .build()
                mediaItemBuilder.setSubtitleConfigurations(listOf(subConfig))
            }
        }

        // A raw file carries every subtitle track of its own too: only the sideloaded one (or none) may show.
        // Anything chosen for the previous item must not leak into this one, hence the reset.
        // Raw file: ask for the chosen audio language up front, so playback does not start on the file's default
        // track and switch a moment later (applyClientTrackSelection still settles same-language tracks).
        val wantedAudioLanguage = episode.audioTracks.getOrNull(audioTrackIndex)?.language?.trim()
            ?.takeIf { clientSelectsTracks && it.isNotEmpty() && !it.equals("und", ignoreCase = true) }
        p.trackSelectionParameters = p.trackSelectionParameters.buildUpon()
            .clearOverridesOfType(androidx.media3.common.C.TRACK_TYPE_AUDIO)
            .clearOverridesOfType(androidx.media3.common.C.TRACK_TYPE_TEXT)
            .setPreferredAudioLanguage(wantedAudioLanguage)
            .setTrackTypeDisabled(
                androidx.media3.common.C.TRACK_TYPE_TEXT,
                clientSelectsTracks && !sideloadedSubtitleWanted
            )
            .build()

        // Install the item at its resume point before preparing, and ignore events from the outgoing item.
        val startMs = if (resolved.requiresInternalSeek) (resolved.targetSeekPositionSeconds * 1000).toLong() else 0L
        p.setMediaItem(mediaItemBuilder.build(), startMs)
        hasLoadedStream = true
        p.addListener(playerListener)
        p.setPlaybackSpeed(currentSpeed)
        p.playWhenReady = wasPlaying
        p.prepare()
        _playerState.update { it.copy(playWhenReady = wasPlaying, playbackSpeed = currentSpeed) }
        startProgressTracker()
    }

    /**
     * Raw-file playback: the player (not the server) picks the audio track that matches the UI selection and shows
     * only the sideloaded subtitle. Groups come in container order, the same order as episode.audioTracks.
     */
    private fun applyClientTrackSelection(tracks: androidx.media3.common.Tracks) {
        val p = player ?: return
        var params = p.trackSelectionParameters
        var changed = false

        val audioGroups = tracks.groups.filter { it.type == androidx.media3.common.C.TRACK_TYPE_AUDIO }
        val wantedAudio = _playerState.value.selectedAudioTrackIndex
        if (audioGroups.size > 1 && wantedAudio in audioGroups.indices && !audioGroups[wantedAudio].isSelected) {
            params = params.buildUpon()
                .setOverrideForType(androidx.media3.common.TrackSelectionOverride(audioGroups[wantedAudio].mediaTrackGroup, 0))
                .build()
            changed = true
        }

        if (sideloadedSubtitleWanted) {
            val textGroups = tracks.groups.filter { it.type == androidx.media3.common.C.TRACK_TYPE_TEXT }
            // The sideloaded track is appended after the container's own, so "last" is the fallback to its id
            val sideloaded = textGroups.firstOrNull { g -> (0 until g.length).any { g.getTrackFormat(it).id == SIDELOADED_SUBTITLE_ID } }
                ?: textGroups.lastOrNull()
            if (sideloaded != null && !sideloaded.isSelected) {
                params = params.buildUpon()
                    .setTrackTypeDisabled(androidx.media3.common.C.TRACK_TYPE_TEXT, false)
                    .setOverrideForType(androidx.media3.common.TrackSelectionOverride(sideloaded.mediaTrackGroup, 0))
                    .build()
                changed = true
            }
        }

        if (changed) p.trackSelectionParameters = params
    }

    private fun handlePlaybackError(error: PlaybackException, episode: Episode) {
        // 3xxx = the container could not be parsed, 4xxx = a decoder failed or refused the format,
        // 5xxx = the audio output failed. All of them mean "this device cannot play the file as it is".
        val isDeviceFailure = error.errorCode in 3000..5999
        val isDecoderFailure = error.errorCode in 4000..4999

        if (isDeviceFailure && clientSelectsTracks && !rawDirectDisabled) {
            // First step down: the server remuxes (video copied, audio to AAC). Far cheaper than a transcode.
            rawDirectDisabled = true
            setupPlayerInstance(
                episode = episode,
                resumePositionSeconds = _playerState.value.absolutePositionSeconds,
                audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
                subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
                forceH264 = hasAppliedCodecFallback
            )
            return
        }

        if (isDecoderFailure && !KuraServer.isProduction && !hasAppliedCodecFallback) {
            hasAppliedCodecFallback = true
            val currentPos = _playerState.value.absolutePositionSeconds
            setupPlayerInstance(
                episode = episode,
                resumePositionSeconds = currentPos,
                audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
                subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
                forceH264 = true
            )
            return
        }

        // Check for HTTP 503 (Transcoding Service Unavailable / Busy)
        val causeMsg = error.cause?.message ?: ""
        val invalidResponseCode = (error.cause as? androidx.media3.datasource.HttpDataSource.InvalidResponseCodeException)
            ?: (error.cause?.cause as? androidx.media3.datasource.HttpDataSource.InvalidResponseCodeException)
        val is503 = invalidResponseCode?.responseCode == 503

        if (is503) {
            if (!hasRetried503) {
                hasRetried503 = true
                val retryAfterSec = invalidResponseCode?.headerFields?.entries
                    ?.firstOrNull { it.key.equals("Retry-After", ignoreCase = true) }
                    ?.value?.firstOrNull()?.trim()?.toIntOrNull()?.coerceIn(1, 60) ?: 5

                _playerState.update {
                    it.copy(
                        isBuffering = true,
                        isTranscodingBusy = true,
                        retryAfterSeconds = retryAfterSec,
                        errorMessage = "El servidor de transcodificación está ocupado. Reintentando en ${retryAfterSec}s..."
                    )
                }

                retry503Job?.cancel()
                retry503Job = viewModelScope.launch {
                    delay(retryAfterSec * 1000L)
                    retry503Job = null
                    _playerState.update {
                        it.copy(
                            isTranscodingBusy = false,
                            retryAfterSeconds = null,
                            errorMessage = null
                        )
                    }
                    val currentPos = _playerState.value.absolutePositionSeconds
                    setupPlayerInstance(
                        episode = episode,
                        resumePositionSeconds = currentPos,
                        audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
                        subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
                        forceH264 = hasAppliedCodecFallback
                    )
                }
                return
            } else {
                _playerState.update {
                    it.copy(
                        isBuffering = false,
                        isTranscodingBusy = false,
                        retryAfterSeconds = null,
                        errorMessage = "El servidor de transcodificación continúa ocupado tras el reintento. Inténtalo más tarde."
                    )
                }
                return
            }
        }

        // A Wi-Fi hiccup after ExoPlayer's own retries: reconnect where it stopped instead of ending on an error.
        val isNetworkFailure = error.errorCode == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_FAILED ||
                error.errorCode == PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_TIMEOUT ||
                error.errorCode == PlaybackException.ERROR_CODE_IO_UNSPECIFIED
        if (isNetworkFailure && networkRetries < MAX_NETWORK_RETRIES) {
            networkRetries++
            _playerState.update { it.copy(isBuffering = true) }
            retry503Job?.cancel()
            retry503Job = viewModelScope.launch {
                delay(NETWORK_RETRY_DELAY_MS * networkRetries)
                retry503Job = null
                setupPlayerInstance(
                    episode = episode,
                    resumePositionSeconds = _playerState.value.absolutePositionSeconds,
                    audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
                    subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
                    forceH264 = hasAppliedCodecFallback
                )
            }
            return
        }

        val msg = when (error.errorCode) {
            PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_FAILED ->
                "Error de conexión con el servidor multimedia. Comprueba la red local."
            PlaybackException.ERROR_CODE_IO_BAD_HTTP_STATUS -> {
                // Classified by the HTTP status the data source reports, not by searching its message text
                when (val code = invalidResponseCode?.responseCode) {
                    401 -> "Tu sesión expiró. Vuelve a iniciar sesión para reproducir."
                    403 -> "Este perfil no puede reproducir esto ahora (contenido restringido o tiempo de pantalla agotado)."
                    404 -> "El archivo de video no fue encontrado en el servidor."
                    409 -> "Procesa y envía este video desde la PC para reproducirlo."
                    416 -> "Rango de reproducción inválido."
                    // The server could not convert the file (ffmpeg missing, damaged file): it says so with a 500
                    500 -> "El servidor no pudo preparar este video. Puede que le falte ffmpeg o que el archivo esté dañado."
                    null -> "El servidor devolvió un error de reproducción HTTP ($causeMsg)"
                    else -> "El servidor devolvió un error de reproducción (HTTP $code)"
                }
            }
            else -> "Error en la reproducción: ${error.localizedMessage ?: "formato no compatible"}"
        }
        _playerState.update { it.copy(isBuffering = false, errorMessage = msg) }
    }

    private fun startProgressTracker() {
        progressTrackingJob?.cancel()
        progressTrackingJob = viewModelScope.launch {
            while (isActive) {
                if (playbackRevoked) break
                val p = player ?: break
                // While a (re)started remux is loading, currentPosition still reflects the previous item;
                // combining it with the new offset would produce bogus jumps (and bogus saves/syncs).
                if (p.playbackState != Player.STATE_READY || pendingSeekTarget != null) {
                    delay(250)
                    continue
                }
                val posMs = p.currentPosition
                val offset = _playerState.value.streamStartOffsetSeconds
                val absPos = StreamResolver.calculateAbsolutePositionSeconds(offset, posMs)
                val duration = _playerState.value.durationSeconds

                val ep = _playerState.value.episode
                val inIntro = ep?.introStart != null && ep.introEnd != null &&
                        absPos >= ep.introStart && absPos <= ep.introEnd
                val outroStart = validOutroStart(ep, duration)
                val credits = creditsWithScene(ep, duration)
                val inCredits = credits != null && absPos >= credits.first && absPos < credits.second - 1f
                // With a scene after the credits there is no "outro" to jump over to the next episode.
                val inOutro = outroStart != null && credits == null && absPos >= outroStart

                // In a party only whoever drives playback skips; guests follow the host's seeks.
                val canSkip = _playerState.value.canControlPlayback
                // Auto skip intro once per episode, so seeking back into the intro is respected
                if (canSkip && inIntro && !introAutoSkipped && userPreferences.autoSkipIntro && ep?.introEnd != null) {
                    introAutoSkipped = true
                    seekToAbsolute(ep.introEnd + 1f)
                    delay(500)
                    continue
                }

                // Auto skip outro: only the credits when a scene follows them, else to the next episode
                if (canSkip && inCredits && !creditsAutoSkipped && userPreferences.autoSkipOutro && credits != null) {
                    creditsAutoSkipped = true
                    seekToAbsolute(credits.second)
                    delay(500)
                    continue
                }
                // Only the host picks the episode: guests follow the host's transition.
                // Keep the tracker alive until confirmed transition, avoiding repeating skip immediately.
                val picksEpisode = watchPartyRepository.activeSession.value?.isHost != false
                if (picksEpisode && inOutro && !outroAutoSkipped && userPreferences.autoSkipOutro && _playerState.value.nextEpisode != null) {
                    outroAutoSkipped = true
                    playNextEpisode()
                }

                _playerState.update {
                    it.copy(
                        positionSeconds = posMs / 1000f,
                        absolutePositionSeconds = absPos,
                        bufferedPercentage = p.bufferedPercentage,
                        isInIntro = inIntro,
                        isInOutro = inOutro,
                        isInCredits = inCredits
                    )
                }

                updateUpNext(absPos, duration)

                // Periodically save progress every 10 seconds
                if (kotlin.math.abs(absPos - lastSavedProgress) >= 10f) {
                    saveCurrentProgress()
                }

                // Host heartbeat: lets late joiners and drifting guests re-align without host action
                val session = watchPartyRepository.activeSession.value
                val nowMs = System.currentTimeMillis()
                if (!isChangingEpisode && session != null && session.isHost && p.isPlaying && nowMs - lastHostHeartbeatAtMs >= HOST_HEARTBEAT_MS) {
                    lastHostHeartbeatAtMs = nowMs
                    launch {
                        watchPartyRepository.syncPlayback(
                            session = session,
                            currentTime = absPos,
                            isPlaying = true,
                            rate = _playerState.value.playbackSpeed,
                            action = "heartbeat",
                            episodeId = episodeId
                        )
                    }
                }

                delay(500)
            }
        }
    }

    private fun stopProgressTracker() {
        progressTrackingJob?.cancel()
        progressTrackingJob = null
    }

    fun saveCurrentProgress() {
        if (playbackRevoked || !hasLoadedStream || pendingSeekTarget != null) return
        val absPos = _playerState.value.absolutePositionSeconds
        val duration = _playerState.value.durationSeconds
        if (absPos > 2f) {
            lastSavedProgress = absPos
            viewModelScope.launch {
                historyRepository.saveProgress(progressIdentity, episodeId, absPos, duration)
            }
        }
    }

    private fun appendPartyMessages(messages: List<PartyMessage>) {
        if (messages.isEmpty()) return
        _playerState.update { state ->
            val known = state.partyMessages.map { it.id }.toHashSet()
            val fresh = messages.filter { it.id !in known }
            if (fresh.isEmpty()) return@update state
            val unreadDelta = if (partyChatOpen) 0 else fresh.count { it.type == "chat" }
            state.copy(
                partyMessages = (state.partyMessages + fresh).takeLast(MAX_PARTY_MESSAGES),
                partyUnreadCount = state.partyUnreadCount + unreadDelta
            )
        }
    }

    fun setPartyChatOpen(open: Boolean) {
        partyChatOpen = open
        if (open) _playerState.update { it.copy(partyUnreadCount = 0) }
    }

    fun sendPartyMessage(text: String) {
        val message = text.trim()
        val session = watchPartyRepository.activeSession.value ?: return
        if (message.isEmpty()) return
        viewModelScope.launch {
            if (watchPartyRepository.sendMessage(session, message).isFailure) {
                _hudMessages.tryEmit("No se pudo enviar el mensaje")
            }
        }
    }

    /** Reactions use the same keys as the web ("flame", "heart", "smile", "sparkles", "thumbs-up"). */
    fun sendPartyReaction(key: String) {
        val session = watchPartyRepository.activeSession.value ?: return
        viewModelScope.launch { watchPartyRepository.sendMessage(session, key, type = "reaction") }
    }

    /** Guests in a host-only room cannot play, pause or seek for everyone. */
    private fun ensureCanControl(): Boolean {
        if (_playerState.value.canControlPlayback) return true
        _hudMessages.tryEmit("El anfitrión controla la reproducción")
        return false
    }

    /** Host, or a guest allowed to drive playback, broadcasts its actions to the room. */
    private fun broadcastPlayback(action: String, currentTime: Float, isPlaying: Boolean, episodeId: String = this.episodeId) {
        val session = watchPartyRepository.activeSession.value ?: return
        if (!session.isHost && session.room?.allowGuestControls != true) return
        viewModelScope.launch {
            watchPartyRepository.syncPlayback(
                session = session,
                currentTime = currentTime,
                isPlaying = isPlaying,
                rate = 1f,
                action = action,
                episodeId = episodeId
            )
        }
    }

    private fun schedulePendingPartySync(decision: SyncDecision, timestampMs: Long) {
        pendingPartySyncDecision = decision
        pendingPartySyncTimestampMs = timestampMs
        pendingPartySyncJob?.cancel()
        pendingPartySyncJob = viewModelScope.launch {
            val nowMs = System.currentTimeMillis()
            val remainingCooldown = (PARTY_SEEK_COOLDOWN_MS - (nowMs - lastPartySeekAtMs)).coerceAtLeast(0L)
            if (remainingCooldown > 0L) {
                delay(remainingCooldown)
            }
            while (_playerState.value.isBuffering) {
                delay(100)
            }
            applyPendingPartySync()
        }
    }

    private fun applyPendingPartySync() {
        val decision = pendingPartySyncDecision ?: return
        val timestampMs = pendingPartySyncTimestampMs
        pendingPartySyncDecision = null
        pendingPartySyncTimestampMs = 0L
        pendingPartySyncJob?.cancel()
        pendingPartySyncJob = null
        executePartySyncDecision(decision, timestampMs)
    }

    private fun executePartySyncDecision(decision: SyncDecision, timestampMs: Long) {
        when (decision.action) {
            PartySyncAction.NONE -> {}
            PartySyncAction.SEEK -> {
                decision.targetPositionSeconds?.let { seekToAbsolute(it, fromPartySync = true) }
            }
            PartySyncAction.PLAY -> {
                play(fromPartySync = true)
            }
            PartySyncAction.PAUSE -> {
                pause(fromPartySync = true)
            }
            PartySyncAction.SEEK_AND_PLAY -> {
                decision.targetPositionSeconds?.let { seekToAbsolute(it, fromPartySync = true) }
                play(fromPartySync = true)
            }
            PartySyncAction.SEEK_AND_PAUSE -> {
                decision.targetPositionSeconds?.let { seekToAbsolute(it, fromPartySync = true) }
                pause(fromPartySync = true)
            }
        }
        val isSeek = decision.action == PartySyncAction.SEEK ||
                decision.action == PartySyncAction.SEEK_AND_PLAY ||
                decision.action == PartySyncAction.SEEK_AND_PAUSE
        if (isSeek) {
            lastPartySeekAtMs = System.currentTimeMillis()
        }
        if (timestampMs > lastAppliedSyncTimestampMs) {
            lastAppliedSyncTimestampMs = timestampMs
        }
    }

    private fun handlePartySync(sync: PartySyncEvent) {
        val session = watchPartyRepository.activeSession.value ?: return

        // Discard older states that have already been applied
        if (WatchPartySyncController.shouldDiscardSync(sync.lastSyncTimestampMs, lastAppliedSyncTimestampMs)) {
            return
        }

        if (session.isHost) {
            val allowGuestControls = sync.allowGuestControls || session.room?.allowGuestControls == true
            val shouldApply = WatchPartySyncController.shouldHostApplyGuestSync(
                allowGuestControls = allowGuestControls,
                lastSyncMember = sync.lastSyncMember,
                ownMemberId = session.memberId,
                incomingTimestampMs = sync.lastSyncTimestampMs,
                lastAppliedTimestampMs = lastAppliedSyncTimestampMs
            )
            if (sync.lastSyncTimestampMs > lastReceivedSyncTimestampMs) {
                lastReceivedSyncTimestampMs = sync.lastSyncTimestampMs
            }
            if (!shouldApply) return
        } else {
            if (sync.lastSyncTimestampMs > lastReceivedSyncTimestampMs) {
                lastReceivedSyncTimestampMs = sync.lastSyncTimestampMs
            }
        }

        // Host moved to another episode: follow them instead of seeking inside the wrong file.
        val hostEpisode = sync.episodeId
        if (!hostEpisode.isNullOrBlank() && hostEpisode != episodeId) {
            saveCurrentProgress()
            _navigationEvents.tryEmit(hostEpisode)
            return
        }

        val currentAbs = _playerState.value.absolutePositionSeconds
        val isPlaying = _playerState.value.isPlaying
        val nowMs = System.currentTimeMillis()

        val decision = WatchPartySyncController.evaluateSync(
            hostEvent = sync,
            clientAbsolutePositionSeconds = currentAbs,
            clientIsPlaying = isPlaying,
            isClientHost = false,
            nowMs = nowMs,
            driftToleranceSeconds = if (currentStreamIsDirect) {
                WatchPartySyncController.DRIFT_TOLERANCE_SECONDS
            } else {
                WatchPartySyncController.TRANSCODED_DRIFT_TOLERANCE_SECONDS
            }
        )

        // Give a just-issued seek time to buffer before judging drift again (avoids seek storms).
        val isSeek = decision.action == PartySyncAction.SEEK ||
                decision.action == PartySyncAction.SEEK_AND_PLAY ||
                decision.action == PartySyncAction.SEEK_AND_PAUSE
        if (isSeek) {
            if (nowMs - lastPartySeekAtMs < PARTY_SEEK_COOLDOWN_MS || _playerState.value.isBuffering) {
                if (decision.action == PartySyncAction.SEEK_AND_PAUSE && isPlaying) {
                    pause(fromPartySync = true)
                }
                schedulePendingPartySync(decision, sync.lastSyncTimestampMs)
                return
            }
        }

        pendingPartySyncJob?.cancel()
        pendingPartySyncJob = null
        pendingPartySyncDecision = null
        executePartySyncDecision(decision, sync.lastSyncTimestampMs)
    }

    fun play(fromPartySync: Boolean = false) {
        if (!fromPartySync && !ensureCanControl()) return
        // Play after the end starts the episode over (ExoPlayer ignores play() once ended).
        if (!fromPartySync && player?.playbackState == Player.STATE_ENDED) {
            upNextDismissed = false
            seekToAbsolute(0f)
        }
        player?.play()
        _playerState.update { it.copy(playWhenReady = true, endScreenVisible = false) }
        scheduleControlsAutoHide()
        if (!fromPartySync) broadcastPlayback("play", _playerState.value.absolutePositionSeconds, isPlaying = true)
    }

    fun pause(fromPartySync: Boolean = false) {
        if (!fromPartySync && !ensureCanControl()) return
        player?.pause()
        _playerState.update { it.copy(playWhenReady = false) }
        showControlsPermanently()
        if (!fromPartySync) broadcastPlayback("pause", _playerState.value.absolutePositionSeconds, isPlaying = false)
    }

    /** Called when the app goes to the background: the periodic save can be up to 10 s behind. */
    fun onAppBackgrounded() {
        if (playbackRevoked) return
        val absPos = _playerState.value.absolutePositionSeconds
        if (absPos > 2f) {
            lastSavedProgress = absPos
            historyRepository.saveProgressDetached(progressIdentity, episodeId, absPos, _playerState.value.durationSeconds)
        }
    }

    fun togglePlayPause() {
        if (_playerState.value.isPlaying) pause() else play()
    }

    fun seekRelative(seconds: Float) {
        if (!ensureCanControl()) return
        val currentAbs = pendingSeekTarget ?: _playerState.value.absolutePositionSeconds
        val duration = _playerState.value.durationSeconds
        val target = (currentAbs + seconds).coerceIn(0f, if (duration > 0) duration else Float.MAX_VALUE)
        seekToAbsolute(target)
    }

    fun seekDoubleTap(forward: Boolean) {
        val seconds = _playerState.value.doubleTapSeekSeconds.toFloat()
        val delta = if (forward) seconds else -seconds
        seekRelative(delta)
    }

    fun seekToAbsolute(requestedSeconds: Float, fromPartySync: Boolean = false) {
        val ep = _playerState.value.episode ?: return
        if (!fromPartySync && !ensureCanControl()) return
        val duration = _playerState.value.durationSeconds
        // Never seek past the last second: landing on the very end fires "ended" right away.
        val targetSeconds = if (duration > 0f) requestedSeconds.coerceIn(0f, (duration - 1f).coerceAtLeast(0f)) else requestedSeconds.coerceAtLeast(0f)
        if (_playerState.value.endScreenVisible && targetSeconds < duration - 1f) {
            _playerState.update { it.copy(endScreenVisible = false) }
        }

        // Must match what is actually loaded: after a codec fallback or audio switch the stream is a
        // remux even if the file itself could be direct-played, and seekTo() cannot move inside it.
        if (currentStreamIsDirect && remuxStartJob == null && pendingSeekJob == null) {
            player?.seekTo((targetSeconds * 1000).toLong())
        } else {
            // Supersede the previous offset lookup before debouncing, so it cannot clear this target.
            remuxStartJob?.cancel()
            remuxStartJob = null
            // Several quick seeks (double taps, scrubbing) become a single stream restart.
            pendingSeekTarget = targetSeconds
            pendingSeekJob?.cancel()
            pendingSeekJob = viewModelScope.launch {
                delay(REMUX_SEEK_DEBOUNCE_MS)
                val target = pendingSeekTarget ?: return@launch
                pendingSeekJob = null
                setupPlayerInstance(
                    episode = ep,
                    resumePositionSeconds = target,
                    audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
                    subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
                    forceH264 = hasAppliedCodecFallback
                )
            }
        }
        if (targetSeconds < upNextTriggerSeconds() - 1f) {
            upNextDismissed = false
            if (_playerState.value.upNextVisible) hideUpNext()
        }
        _playerState.update { it.copy(absolutePositionSeconds = targetSeconds) }
        scheduleControlsAutoHide()
        if (!fromPartySync) broadcastPlayback("seek", targetSeconds, isPlaying = _playerState.value.isPlaying)
    }

    fun selectAudioTrack(index: Int) {
        val ep = _playerState.value.episode ?: return
        val currentAbs = _playerState.value.absolutePositionSeconds
        if (index !in ep.audioTracks.indices || index == _playerState.value.selectedAudioTrackIndex) return
        _playerState.update { it.copy(selectedAudioTrackIndex = index) }

        if (clientSelectsTracks) {
            // Everything is in the file: switch on the player, without reloading or interrupting playback
            player?.let { applyClientTrackSelection(it.currentTracks) }
            return
        }

        setupPlayerInstance(
            episode = ep,
            resumePositionSeconds = currentAbs,
            audioTrackIndex = index,
            subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
            forceH264 = hasAppliedCodecFallback
        )
    }

    fun selectSubtitleTrack(index: Int) {
        val ep = _playerState.value.episode ?: return
        val currentSubIndex = _playerState.value.selectedSubtitleTrackIndex

        // If the track is already active, do not restart playback
        if (index == currentSubIndex) return

        // Bitmap tracks (PGS/VobSub) cannot be displayed: preserve current track and alert user
        if (index >= 0 && index < ep.subtitleTracks.size) {
            val track = ep.subtitleTracks[index]
            if (track.isBitmap) {
                _hudMessages.tryEmit("Subtítulos no compatibles")
                return
            }
        }

        val currentAbs = _playerState.value.absolutePositionSeconds
        _playerState.update { it.copy(selectedSubtitleTrackIndex = index) }

        setupPlayerInstance(
            episode = ep,
            resumePositionSeconds = currentAbs,
            audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
            subtitleTrackIndex = index,
            forceH264 = hasAppliedCodecFallback
        )
    }

    fun setPlaybackSpeed(speed: Float) {
        if (speed != 1f && watchPartyRepository.activeSession.value != null) {
            _hudMessages.tryEmit("La velocidad es fija durante un Watch Party")
            return
        }
        player?.setPlaybackSpeed(speed)
        _playerState.update { it.copy(playbackSpeed = speed) }
    }

    fun startTemporary2x() {
        if (watchPartyRepository.activeSession.value != null) return
        if (speedBeforeTemporary2x == null) {
            speedBeforeTemporary2x = _playerState.value.playbackSpeed
            setPlaybackSpeed(2.0f)
        }
    }

    fun stopTemporary2x() {
        val restore = speedBeforeTemporary2x ?: return
        speedBeforeTemporary2x = null
        setPlaybackSpeed(restore)
    }

    fun setFitMode(mode: VideoFitMode) {
        _playerState.update { it.copy(videoFitMode = mode) }
    }

    fun toggleFitMode() {
        val next = when (_playerState.value.videoFitMode) {
            VideoFitMode.FIT -> VideoFitMode.ZOOM
            VideoFitMode.ZOOM -> VideoFitMode.STRETCH
            VideoFitMode.STRETCH -> VideoFitMode.FIT
        }
        _playerState.update { it.copy(videoFitMode = next) }
    }

    fun onScreenTap() {
        if (_playerState.value.controlsLocked) {
            // When locked, tapping shows ONLY the unlock button for 3s
            _playerState.update { it.copy(controlsVisible = true) }
            scheduleControlsAutoHide()
        } else {
            toggleControls()
        }
    }

    fun toggleControls() {
        if (_playerState.value.controlsLocked) return
        val visible = !_playerState.value.controlsVisible
        _playerState.update { it.copy(controlsVisible = visible) }
        if (visible && _playerState.value.isPlaying) {
            scheduleControlsAutoHide()
        }
    }

    fun toggleLock() {
        val nextLocked = !_playerState.value.controlsLocked
        _playerState.update {
            it.copy(
                controlsLocked = nextLocked,
                controlsVisible = !nextLocked // hide controls immediately when locking
            )
        }
    }

    fun skipIntro() {
        val ep = _playerState.value.episode
        val target = ep?.introEnd
        if (target != null) {
            introAutoSkipped = true
            seekToAbsolute(target + 1f)
        }
    }

    fun skipOutro() {
        playNextEpisode()
    }

    /** Jumps over ending credits to the scene that follows them. */
    fun skipCredits() {
        val ep = _playerState.value.episode
        val credits = creditsWithScene(ep, _playerState.value.durationSeconds) ?: return
        creditsAutoSkipped = true
        seekToAbsolute(credits.second)
    }

    /** Outro mark if plausible: one in the first half of the episode is a bad AniSkip submission. */
    private fun validOutroStart(ep: Episode?, duration: Float): Float? =
        ep?.outroStart?.takeIf { duration <= 0f || (it > duration * 0.5f && it < duration - 5f) }

    /** Ending credits with a scene after them (start, end), or null. */
    private fun creditsWithScene(ep: Episode?, duration: Float): Pair<Float, Float>? {
        val start = validOutroStart(ep, duration) ?: return null
        val end = ep?.outroEnd ?: return null
        if (duration <= 0f || end <= start || duration - end < 30f) return null
        return start to end
    }

    fun playNextEpisode() {
        val next = _playerState.value.nextEpisode ?: return
        playEpisode(next.id)
    }

    /** Switches to another episode of the show (episode panel, next episode, auto-advance). */
    fun playEpisode(targetEpisodeId: String) {
        if (isChangingEpisode) return
        if (targetEpisodeId == episodeId) return
        val next = _playerState.value.showEpisodes.firstOrNull { it.id == targetEpisodeId }
            ?: _playerState.value.nextEpisode?.takeIf { it.id == targetEpisodeId }
            ?: return
        val session = watchPartyRepository.activeSession.value
        if (session != null && !session.isHost) {
            _hudMessages.tryEmit("El anfitrión elige el episodio")
            return
        }
        saveCurrentProgress()
        cancelNextEpisodeCountdown()

        if (session != null) {
            isChangingEpisode = true
            viewModelScope.launch {
                try {
                    val syncResult = watchPartyRepository.syncPlayback(
                        session = session,
                        currentTime = 0f,
                        isPlaying = true,
                        rate = 1f,
                        action = "change_episode",
                        episodeId = next.id
                    )
                    if (syncResult.isSuccess) {
                        _navigationEvents.tryEmit(next.id)
                    } else {
                        isChangingEpisode = false
                        val errorMsg = syncResult.exceptionOrNull()?.message
                            ?: "No se pudo sincronizar el cambio de episodio en la sala"
                        _hudMessages.tryEmit(errorMsg)
                    }
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    isChangingEpisode = false
                    _hudMessages.tryEmit("No se pudo sincronizar el cambio de episodio en la sala: ${e.message ?: "error"}")
                }
            }
        } else {
            _navigationEvents.tryEmit(next.id)
        }
    }

    fun createWatchParty(
        roomName: String = "Watch Party",
        isPublic: Boolean = true,
        onCreated: ((ActivePartySession) -> Unit)? = null
    ) {
        viewModelScope.launch {
            val ep = _playerState.value.episode ?: return@launch
            val defaultName = _playerState.value.show?.let { "${it.title} - T${ep.seasonNumber}E${ep.episodeNumber}" }
                ?: roomName
            val result = watchPartyRepository.createRoom(
                episodeId = ep.id,
                roomName = defaultName,
                isPublic = isPublic
            )
            if (result.isSuccess) {
                val session = result.getOrThrow()
                partyPlaybackContext.setPartyPlayback(session.roomId, session.streamTicket)
                watchPartyRepository.startListening(baseUrl, session)
                onCreated?.invoke(session)
            } else {
                _playerState.update {
                    it.copy(errorMessage = "Error al crear la sala: ${result.exceptionOrNull()?.message}")
                }
            }
        }
    }

    fun leaveWatchParty() {
        pendingPartySyncJob?.cancel()
        pendingPartySyncJob = null
        pendingPartySyncDecision = null
        lastAppliedSyncTimestampMs = 0L
        lastReceivedSyncTimestampMs = 0L
        partyPlaybackContext.clear()
        viewModelScope.launch {
            val session = watchPartyRepository.activeSession.value ?: return@launch
            watchPartyRepository.leaveRoom(
                roomId = session.roomId,
                memberId = session.memberId,
                memberToken = session.memberToken
            )
        }
    }

    private fun onPlaybackEnded() {
        val duration = _playerState.value.durationSeconds
        // A guest that ran off the end while the host is still mid-episode re-aligns instead.
        val session = watchPartyRepository.activeSession.value
        val hostSync = lastPartySync
        if (session != null && !session.isHost && hostSync != null && duration > 0f) {
            val hostAt = WatchPartySyncController.expectedHostPositionSeconds(hostSync, System.currentTimeMillis())
            if (duration - hostAt > END_GUARD_SECONDS) {
                seekToAbsolute(hostAt, fromPartySync = true)
                if (hostSync.isPlaying) play(fromPartySync = true)
                return
            }
        }
        // A remux can report the end long before the episode does when the connection drops.
        val position = _playerState.value.absolutePositionSeconds
        if (!currentStreamIsDirect && duration > 0f && duration - position > END_GUARD_SECONDS) {
            retryPlayback()
            return
        }

        saveCurrentProgress()
        if (sleepTimer.onEpisodeEnded()) {
            nextCountdownJob?.cancel()
            upNextDismissed = true
            _playerState.update { it.copy(upNextVisible = false, nextEpisodeCountdown = null, endScreenVisible = true) }
            showControlsPermanently()
            return
        }
        val next = _playerState.value.nextEpisode
        if (next != null && canAutoAdvance() && !upNextDismissed) {
            playNextEpisode()
        } else {
            nextCountdownJob?.cancel()
            _playerState.update { it.copy(upNextVisible = false, nextEpisodeCountdown = null, endScreenVisible = true) }
            showControlsPermanently()
        }
    }

    /** End screen "Volver a ver". */
    fun replayEpisode() {
        sleepTimer.clearAutoAdvanceBlock()
        upNextDismissed = false
        introAutoSkipped = false
        creditsAutoSkipped = false
        outroAutoSkipped = false
        _playerState.update { it.copy(endScreenVisible = false) }
        seekToAbsolute(0f)
        play()
    }

    private fun canAutoAdvance(): Boolean {
        if (sleepTimer.blocksAutoAdvance()) return false
        val session = watchPartyRepository.activeSession.value
        return userPreferences.autoPlayNext && (session == null || session.isHost)
    }

    /** Credits start (when the episode has a valid outro mark) or the last 20 seconds. */
    private fun upNextTriggerSeconds(): Float {
        val duration = _playerState.value.durationSeconds
        val ep = _playerState.value.episode
        // A scene after the credits must not be skipped by the countdown.
        val outro = validOutroStart(ep, duration)
        if (outro != null && creditsWithScene(ep, duration) == null) return outro
        return if (duration > 120f) duration - 20f else Float.MAX_VALUE
    }

    private fun updateUpNext(absPos: Float, duration: Float) {
        if (_playerState.value.nextEpisode == null || upNextDismissed || duration <= 0f) return
        if (absPos >= upNextTriggerSeconds()) {
            if (!_playerState.value.upNextVisible) showUpNext(absPos, duration)
        } else if (_playerState.value.upNextVisible) {
            hideUpNext()
        }
    }

    private fun showUpNext(absPos: Float, duration: Float) {
        _playerState.update { it.copy(upNextVisible = true) }
        nextCountdownJob?.cancel()
        if (!canAutoAdvance()) return
        var seconds = minOf(UP_NEXT_COUNTDOWN_SECONDS, kotlin.math.ceil(duration - absPos).toInt().coerceAtLeast(1))
        nextCountdownJob = viewModelScope.launch {
            _playerState.update { it.copy(nextEpisodeCountdown = seconds) }
            while (seconds > 0) {
                delay(1000)
                // The countdown waits while the video is paused.
                if (player?.isPlaying == true) seconds--
                _playerState.update { it.copy(nextEpisodeCountdown = seconds) }
            }
            if (canAutoAdvance()) {
                playNextEpisode()
            }
        }
    }

    private fun hideUpNext() {
        nextCountdownJob?.cancel()
        _playerState.update { it.copy(upNextVisible = false, nextEpisodeCountdown = null) }
    }

    /** "Ver créditos": hide the card and do not jump to the next episode on its own. */
    fun cancelNextEpisodeCountdown() {
        upNextDismissed = true
        hideUpNext()
    }

    /** Re-prepares the stream where it failed (a plain seek does not leave the error state). */
    fun retryPlayback() {
        val ep = _playerState.value.episode
        if (ep == null) {
            startPlayback()
            return
        }
        hasRetried503 = false
        networkRetries = 0
        _playerState.update { it.copy(errorMessage = null, isTranscodingBusy = false, retryAfterSeconds = null) }

        val session = watchPartyRepository.activeSession.value
        val roomSync = watchPartyRepository.lastRoomSync()
        val reconnectState = WatchPartySyncController.resolveReconnectState(
            session = session,
            roomSync = roomSync,
            episodeId = episodeId,
            fallbackPositionSeconds = _playerState.value.absolutePositionSeconds,
            nowMs = System.currentTimeMillis()
        )
        if (session != null && !session.isHost && roomSync != null) {
            lastPartySync = roomSync
        }

        viewModelScope.launch {
            val connected = player ?: awaitPlayer() ?: return@launch
            if (isCleared || playbackRevoked) return@launch
            player = connected
            setupPlayerInstance(
                episode = ep,
                resumePositionSeconds = reconnectState.positionSeconds,
                audioTrackIndex = _playerState.value.selectedAudioTrackIndex,
                subtitleTrackIndex = _playerState.value.selectedSubtitleTrackIndex,
                forceH264 = hasAppliedCodecFallback,
                initialPlayWhenReady = reconnectState.playWhenReady
            )
        }
    }

    /** Keeps the controls up while the user is interacting with them (e.g. dragging the seek bar). */
    fun onUserInteraction() {
        if (_playerState.value.controlsVisible && !_playerState.value.controlsLocked) {
            scheduleControlsAutoHide()
        }
    }

    private fun scheduleControlsAutoHide() {
        autoHideControlsJob?.cancel()
        autoHideControlsJob = viewModelScope.launch {
            delay(4000)
            if (_playerState.value.isPlaying) {
                _playerState.update { it.copy(controlsVisible = false) }
            }
        }
    }

    private fun showControlsPermanently() {
        autoHideControlsJob?.cancel()
        _playerState.update { it.copy(controlsVisible = true) }
    }

    fun hideControls() {
        autoHideControlsJob?.cancel()
        _playerState.update { it.copy(controlsVisible = false) }
    }

    fun showControls() {
        _playerState.update { it.copy(controlsVisible = true) }
        if (_playerState.value.isPlaying) {
            scheduleControlsAutoHide()
        }
    }

    fun setSleepTimerMinutes(minutes: Int) {
        if (_playerState.value.isWatchPartyActive) return
        val profileId = userPreferences.activeProfileId ?: ""
        sleepTimer.setTimer(SleepTimerMode.Minutes(minutes), profileId)
    }

    fun setSleepTimerEndOfEpisode() {
        if (_playerState.value.isWatchPartyActive) return
        val profileId = userPreferences.activeProfileId ?: ""
        sleepTimer.setTimer(SleepTimerMode.EndOfEpisode, profileId)
        cancelNextEpisodeCountdown()
    }

    fun cancelSleepTimer() {
        sleepTimer.cancel()
    }

    private fun onSleepTimerExpired() {
        player?.pause()
        saveCurrentProgress()
        cancelNextEpisodeCountdown()
        upNextDismissed = true
        _playerState.update {
            it.copy(
                playWhenReady = false,
                upNextVisible = false,
                nextEpisodeCountdown = null,
                endScreenVisible = false
            )
        }
        showControlsPermanently()
    }

    fun getPlayer(): Player? = player

    /**
     * The next episode's screen claimed the shared player. Save this episode where it was last seen
     * playing (tracked while this screen still owned the player) and stop listening: every later event
     * and position belongs to the other episode.
     */
    private fun onPlaybackTakenOver() {
        if (playbackRevoked) return
        playbackRevoked = true
        player?.removeListener(playerListener)
        stopProgressTracker()
        pendingSeekJob?.cancel()
        remuxStartJob?.cancel()
        nextCountdownJob?.cancel()
        retry503Job?.cancel()
        retry503Job = null
        val frozen = pendingSeekTarget ?: _playerState.value.absolutePositionSeconds
        if (frozen > 2f) {
            historyRepository.saveProgressDetached(progressIdentity, episodeId, frozen, _playerState.value.durationSeconds)
        }
    }

    override fun onCleared() {
        isCleared = true
        // viewModelScope is already cancelled here, so the final save must run on a detached scope.
        val p = player
        if (!playbackRevoked && hasLoadedStream) {
            val finalPosition = if (p != null && p.playbackState == Player.STATE_READY && pendingSeekTarget == null) {
                StreamResolver.calculateAbsolutePositionSeconds(_playerState.value.streamStartOffsetSeconds, p.currentPosition)
            } else {
                pendingSeekTarget ?: _playerState.value.absolutePositionSeconds
            }
            if (finalPosition > 2f) {
                historyRepository.saveProgressDetached(progressIdentity, episodeId, finalPosition, _playerState.value.durationSeconds)
            }
        }
        stopProgressTracker()
        pendingPartySyncJob?.cancel()
        pendingPartySyncJob = null
        pendingPartySyncDecision = null
        pendingSeekJob?.cancel()
        nextCountdownJob?.cancel()
        retry503Job?.cancel()
        retry503Job = null
        p?.removeListener(playerListener)
        // Leaving the player must stop audio, unless the next episode's screen already took over.
        playbackConnectionManager.stopIfOwner(this)
        player = null
        super.onCleared()
    }

    private companion object {
        /** Format id of the subtitle sideloaded from /api/subtitles (a raw container may carry tracks of its own). */
        const val SIDELOADED_SUBTITLE_ID = "kura-sideloaded-subtitle"
        const val RESUME_NOTICE_MIN_SECONDS = 30f
        const val PARTY_SEEK_COOLDOWN_MS = 4_000L
        const val HOST_HEARTBEAT_MS = 10_000L
        const val REMUX_SEEK_DEBOUNCE_MS = 400L
        const val UP_NEXT_COUNTDOWN_SECONDS = 10
        const val END_GUARD_SECONDS = 30f
        const val MAX_NETWORK_RETRIES = 3
        const val REMUX_START_TIMEOUT_MS = 2_500L
        const val NETWORK_RETRY_DELAY_MS = 1_500L

        /** No raw file, but audio support is still asked of the device so the server converts what it must. */
        val RemuxOnlyDecoders = object : VideoDecoderSupport {
            override fun canDecode(codec: String, bitDepth: Int) = false
            override fun canDecodeAudio(codec: String) = DeviceVideoDecoders.canDecodeAudio(codec)
        }
        const val MAX_PARTY_MESSAGES = 150
    }
}
