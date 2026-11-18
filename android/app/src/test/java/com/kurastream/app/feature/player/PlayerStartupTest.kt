package com.kurastream.app.feature.player

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.viewModelScope
import androidx.media3.common.Player
import com.kurastream.app.core.model.Episode
import com.kurastream.app.core.player.PlaybackConnectionManager
import com.kurastream.app.core.player.SleepTimer
import com.kurastream.app.core.preferences.KuraPreferencesDataSource
import com.kurastream.app.core.preferences.UserSessionPreferences
import com.kurastream.app.core.repository.CatalogRepository
import com.kurastream.app.core.repository.HistoryRepository
import com.kurastream.app.core.repository.WatchPartyRepository
import io.mockk.coEvery
import io.mockk.coVerify
import io.mockk.every
import io.mockk.mockk
import io.mockk.slot
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.test.setMain
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class PlayerStartupTest {
    @Test
    fun episodeAndResumeRequestsOverlapConnectionToPlayer() = runTest {
        Dispatchers.setMain(StandardTestDispatcher(testScheduler))
        val catalog = mockk<CatalogRepository>()
        val history = mockk<HistoryRepository>()
        val connection = mockk<PlaybackConnectionManager>()
        val preferences = mockk<KuraPreferencesDataSource>()
        val party = mockk<WatchPartyRepository>()
        val connectionFailed = slot<(Throwable) -> Unit>()
        every { connection.player } returns MutableStateFlow<Player?>(null)
        every { connection.getPlayer(capture(connectionFailed), any()) } returns Unit
        every { preferences.preferencesFlow } returns MutableStateFlow(UserSessionPreferences())
        every { party.activeSession } returns MutableStateFlow(null)
        every { party.realtimeEvents } returns emptyFlow()
        every { history.screenTimeLimitReached } returns MutableSharedFlow()
        coEvery { catalog.getEpisodeDetails("ep") } returns Result.success(Episode(id = "ep", showId = "show"))
        coEvery { catalog.getShowDetails("show") } coAnswers { awaitCancellation() }
        coEvery { history.pendingPosition(any(), "ep") } returns null
        coEvery { history.getProgress("ep") } coAnswers { awaitCancellation() }

        val viewModel = PlayerViewModel(
            SavedStateHandle(mapOf("episodeId" to "ep")),
            mockk(), catalog, history, preferences, connection, party, mockk(), SleepTimer()
        )
        try {
            runCurrent()
            assertTrue(connectionFailed.isCaptured)
            coVerify(exactly = 1) { catalog.getEpisodeDetails("ep") }
            coVerify(exactly = 1) { catalog.getShowDetails("show") }
            coVerify(exactly = 1) { history.getProgress("ep") }

            connectionFailed.captured(IllegalStateException("controller unavailable"))
            runCurrent()
            assertFalse(viewModel.playerState.value.isBuffering)
            assertTrue(viewModel.playerState.value.errorMessage.orEmpty().contains("controller unavailable"))
        } finally {
            viewModel.viewModelScope.cancel()
            runCurrent()
            Dispatchers.resetMain()
        }
    }
}
