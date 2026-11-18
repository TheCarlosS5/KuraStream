package com.kurastream.app.feature.auth

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.kurastream.app.core.model.User
import com.kurastream.app.core.network.KuraApiService
import com.kurastream.app.core.network.ServerUrlResolver
import com.kurastream.app.core.preferences.KuraPreferencesDataSource
import com.kurastream.app.core.repository.AuthRepository
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

data class AuthUiState(
    val usernameInput: String = "",
    val passwordInput: String = "",
    val isLoading: Boolean = false,
    val errorMessage: String? = null,
    // Poster URLs of the server's library for the film-reel header; empty shows plain frames.
    val showcasePosters: List<String> = emptyList()
)

// Same rule as the server (AuthController::register): 3-32 letters, digits, dot, dash, underscore.
private val USERNAME_PATTERN = Regex("^[A-Za-z0-9_.-]{3,32}$")

@HiltViewModel
class AuthViewModel @Inject constructor(
    private val authRepository: AuthRepository,
    private val apiService: KuraApiService,
    private val preferencesDataSource: KuraPreferencesDataSource
) : ViewModel() {

    private val _uiState = MutableStateFlow(AuthUiState())
    val uiState: StateFlow<AuthUiState> = _uiState.asStateFlow()

    init {
        loadShowcase()
    }

    private fun loadShowcase() {
        viewModelScope.launch {
            val posters = try {
                val baseUrl = preferencesDataSource.preferencesFlow.first().activeServerUrl.orEmpty()
                apiService.getShows()
                    .map { ServerUrlResolver.buildMediaUrl(baseUrl, it.posterPath.orEmpty()) }
                    .filter { it.isNotBlank() }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                // A server that hides its catalogue before sign-in just gets plain frames.
                emptyList()
            }
            _uiState.update { it.copy(showcasePosters = posters) }
        }
    }

    fun onUsernameChanged(newUsername: String) {
        _uiState.update { it.copy(usernameInput = newUsername, errorMessage = null) }
    }

    fun onPasswordChanged(newPassword: String) {
        _uiState.update { it.copy(passwordInput = newPassword, errorMessage = null) }
    }

    fun login(onSuccess: (User) -> Unit) {
        val state = _uiState.value
        if (state.usernameInput.isBlank() || state.passwordInput.isBlank()) {
            _uiState.update { it.copy(errorMessage = "Usuario y contraseña requeridos") }
            return
        }

        _uiState.update { it.copy(isLoading = true, errorMessage = null) }
        viewModelScope.launch {
            val result = authRepository.login(state.usernameInput.trim(), state.passwordInput)
            if (result.isSuccess) {
                _uiState.update { it.copy(isLoading = false) }
                onSuccess(result.getOrThrow())
            } else {
                val msg = result.exceptionOrNull()?.message ?: "Error al iniciar sesión"
                _uiState.update { it.copy(isLoading = false, errorMessage = msg) }
            }
        }
    }

    fun register(onSuccess: (User) -> Unit) {
        val state = _uiState.value
        if (state.usernameInput.isBlank() || state.passwordInput.isBlank()) {
            _uiState.update { it.copy(errorMessage = "Usuario y contraseña requeridos") }
            return
        }

        if (!USERNAME_PATTERN.matches(state.usernameInput.trim())) {
            _uiState.update {
                it.copy(errorMessage = "El usuario debe tener entre 3 y 32 caracteres: letras, números, punto, guion o guion bajo")
            }
            return
        }

        if (state.passwordInput.length < 8) {
            _uiState.update { it.copy(errorMessage = "La contraseña debe tener al menos 8 caracteres") }
            return
        }

        _uiState.update { it.copy(isLoading = true, errorMessage = null) }
        viewModelScope.launch {
            val result = authRepository.register(state.usernameInput.trim(), state.passwordInput)
            if (result.isSuccess) {
                _uiState.update { it.copy(isLoading = false) }
                onSuccess(result.getOrThrow())
            } else {
                val msg = result.exceptionOrNull()?.message ?: "Error al registrar la cuenta"
                _uiState.update { it.copy(isLoading = false, errorMessage = msg) }
            }
        }
    }
}
