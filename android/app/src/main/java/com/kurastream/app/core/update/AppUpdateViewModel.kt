package com.kurastream.app.core.update

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.kurastream.app.BuildConfig
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

/** The in-app update offer shown over the home screen. */
sealed interface UpdateUiState {
    data object None : UpdateUiState
    data class Available(val update: AppUpdate) : UpdateUiState
    data class Downloading(val update: AppUpdate, val percent: Int) : UpdateUiState
    data class ReadyToInstall(val update: AppUpdate, val file: java.io.File) : UpdateUiState
    data class Failed(val update: AppUpdate, val message: String) : UpdateUiState
}

@HiltViewModel
class AppUpdateViewModel @Inject constructor(
    private val appUpdateRepository: AppUpdateRepository
) : ViewModel() {
    private val _updateState = MutableStateFlow<UpdateUiState>(UpdateUiState.None)
    val updateState: StateFlow<UpdateUiState> = _updateState.asStateFlow()
    private var updateJob: Job? = null

    private var dismissedVersion: Int? = null

    suspend fun observeInForeground() {
        // Debug uses a different app id and cannot install the published release over itself.
        if (BuildConfig.DEBUG) return
        while (true) {
            if (_updateState.value == UpdateUiState.None) {
                val update = appUpdateRepository.checkForUpdate()
                if (update != null && update.versionCode != dismissedVersion && _updateState.value == UpdateUiState.None) {
                    _updateState.value = UpdateUiState.Available(update)
                }
            }
            delay(15 * 60 * 1000L)
        }
    }

    fun startUpdateDownload() {
        val update = when (val s = _updateState.value) {
            is UpdateUiState.Available -> s.update
            is UpdateUiState.Failed -> s.update
            else -> return
        }
        _updateState.value = UpdateUiState.Downloading(update, 0)
        val previousDownload = updateJob
        updateJob = viewModelScope.launch {
            previousDownload?.join()
            appUpdateRepository.download(update).collect { event ->
                _updateState.value = when (event) {
                    is UpdateDownload.Progress -> UpdateUiState.Downloading(update, event.percent)
                    is UpdateDownload.Ready -> UpdateUiState.ReadyToInstall(update, event.file)
                    is UpdateDownload.Failed -> UpdateUiState.Failed(update, event.message)
                }
            }
        }
    }

    fun dismissUpdate() {
        dismissedVersion = when (val state = _updateState.value) {
            is UpdateUiState.Available -> state.update.versionCode
            is UpdateUiState.Downloading -> state.update.versionCode
            is UpdateUiState.ReadyToInstall -> state.update.versionCode
            is UpdateUiState.Failed -> state.update.versionCode
            UpdateUiState.None -> dismissedVersion
        }
        updateJob?.cancel()
        _updateState.value = UpdateUiState.None
    }

    fun installIntent(file: java.io.File) = appUpdateRepository.installIntent(file)
}
