package com.kurastream.app.core.preferences

import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.*
import com.kurastream.app.core.network.KuraServer
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.catch
import kotlinx.coroutines.flow.map
import java.io.IOException

data class UserSessionPreferences(
    val activeServerId: String? = null,
    val activeServerUrl: String? = null,
    val activeUsername: String? = null,
    val activeProfileId: String? = null,
    val activeProfileName: String? = null,
    val isKidsMode: Boolean = false,
    val autoSkipIntro: Boolean = false,
    val autoSkipOutro: Boolean = false,
    val autoPlayNext: Boolean = true,
    val preferredAudioLanguage: String = "jpn",
    val preferredSubtitleLanguage: String = "spa",
    val doubleTapSeekSeconds: Int = 10,
    val reducedMotion: Boolean = false,
    /** Subtitle size multiplier; 0 keeps the sizes embedded in the subtitle file. */
    val subtitleScale: Float = 0f
)

class KuraPreferencesDataSource(
    private val dataStore: DataStore<Preferences>
) {
    private object Keys {
        val ACTIVE_SERVER_ID = stringPreferencesKey("active_server_id")
        val ACTIVE_SERVER_URL = stringPreferencesKey("active_server_url")
        val ACTIVE_USERNAME = stringPreferencesKey("active_username")
        val ACTIVE_PROFILE_ID = stringPreferencesKey("active_profile_id")
        val ACTIVE_PROFILE_NAME = stringPreferencesKey("active_profile_name")
        val IS_KIDS_MODE = booleanPreferencesKey("is_kids_mode")

        val AUTO_SKIP_INTRO = booleanPreferencesKey("auto_skip_intro")
        val AUTO_SKIP_OUTRO = booleanPreferencesKey("auto_skip_outro")
        val AUTO_PLAY_NEXT = booleanPreferencesKey("auto_play_next")
        val PREF_AUDIO_LANG = stringPreferencesKey("pref_audio_lang")
        val PREF_SUB_LANG = stringPreferencesKey("pref_sub_lang")
        val DOUBLE_TAP_SEEK = intPreferencesKey("double_tap_seek")
        val REDUCED_MOTION = booleanPreferencesKey("reduced_motion")
        val SUBTITLE_SCALE = floatPreferencesKey("subtitle_scale")
        val DISMISSED_CONTINUE = stringSetPreferencesKey("dismissed_continue")
    }

    /**
     * "Quitar de Continuar viendo" entries ("profileId|episodeId"). Keyed by the card's episode, so
     * the show comes back on its own once the profile watches further.
     */
    val dismissedContinueFlow: Flow<Set<String>> = dataStore.data
        .catch { exception -> if (exception is IOException) emit(emptyPreferences()) else throw exception }
        .map { prefs -> prefs[Keys.DISMISSED_CONTINUE] ?: emptySet() }

    suspend fun dismissContinueEntry(key: String) {
        dataStore.edit { prefs ->
            // Bounded: only the most recent dismissals matter.
            prefs[Keys.DISMISSED_CONTINUE] = ((prefs[Keys.DISMISSED_CONTINUE] ?: emptySet()) + key).toList().takeLast(200).toSet()
        }
    }

    val preferencesFlow: Flow<UserSessionPreferences> = dataStore.data
        .catch { exception ->
            if (exception is IOException) {
                emit(emptyPreferences())
            } else {
                throw exception
            }
        }
        .map { prefs ->
            val isOfficial = KuraServer.isOfficial(prefs[Keys.ACTIVE_SERVER_URL])
            UserSessionPreferences(
                activeServerId = if (isOfficial) prefs[Keys.ACTIVE_SERVER_ID] ?: KuraServer.ID else KuraServer.ID,
                activeServerUrl = KuraServer.URL,
                activeUsername = if (isOfficial) prefs[Keys.ACTIVE_USERNAME] else null,
                activeProfileId = if (isOfficial) prefs[Keys.ACTIVE_PROFILE_ID] else null,
                activeProfileName = if (isOfficial) prefs[Keys.ACTIVE_PROFILE_NAME] else null,
                isKidsMode = isOfficial && (prefs[Keys.IS_KIDS_MODE] ?: false),
                autoSkipIntro = prefs[Keys.AUTO_SKIP_INTRO] ?: false,
                autoSkipOutro = prefs[Keys.AUTO_SKIP_OUTRO] ?: false,
                autoPlayNext = prefs[Keys.AUTO_PLAY_NEXT] ?: true,
                preferredAudioLanguage = prefs[Keys.PREF_AUDIO_LANG] ?: "jpn",
                preferredSubtitleLanguage = prefs[Keys.PREF_SUB_LANG] ?: "spa",
                doubleTapSeekSeconds = prefs[Keys.DOUBLE_TAP_SEEK] ?: 10,
                reducedMotion = prefs[Keys.REDUCED_MOTION] ?: false,
                subtitleScale = prefs[Keys.SUBTITLE_SCALE] ?: 0f
            )
        }

    suspend fun setActiveServer(serverId: String, serverUrl: String) {
        require(KuraServer.isOfficial(serverUrl)) { "El servidor de KuraStream es fijo" }
        dataStore.edit { prefs ->
            prefs[Keys.ACTIVE_SERVER_ID] = serverId
            prefs[Keys.ACTIVE_SERVER_URL] = KuraServer.URL
        }
    }

    /** Returns true when credentials from a previous custom server must be discarded. */
    suspend fun initializeOfficialServer(): Boolean {
        var changedServer = false
        dataStore.edit { prefs ->
            if (!KuraServer.isOfficial(prefs[Keys.ACTIVE_SERVER_URL])) {
                changedServer = true
                prefs[Keys.ACTIVE_SERVER_ID] = KuraServer.ID
                prefs.remove(Keys.ACTIVE_USERNAME)
                prefs.remove(Keys.ACTIVE_PROFILE_ID)
                prefs.remove(Keys.ACTIVE_PROFILE_NAME)
                prefs.remove(Keys.IS_KIDS_MODE)
            }
            if (prefs[Keys.ACTIVE_SERVER_ID].isNullOrBlank()) prefs[Keys.ACTIVE_SERVER_ID] = KuraServer.ID
            prefs[Keys.ACTIVE_SERVER_URL] = KuraServer.URL
        }
        return changedServer
    }

    suspend fun setActiveUser(username: String) {
        dataStore.edit { prefs ->
            prefs[Keys.ACTIVE_USERNAME] = username
        }
    }

    suspend fun setActiveProfile(profileId: String, profileName: String, isKids: Boolean) {
        dataStore.edit { prefs ->
            prefs[Keys.ACTIVE_PROFILE_ID] = profileId
            prefs[Keys.ACTIVE_PROFILE_NAME] = profileName
            prefs[Keys.IS_KIDS_MODE] = isKids
        }
    }

    suspend fun updatePlayerPreferences(
        autoSkipIntro: Boolean,
        autoSkipOutro: Boolean,
        autoPlayNext: Boolean,
        audioLang: String,
        subLang: String,
        seekSeconds: Int
    ) {
        dataStore.edit { prefs ->
            prefs[Keys.AUTO_SKIP_INTRO] = autoSkipIntro
            prefs[Keys.AUTO_SKIP_OUTRO] = autoSkipOutro
            prefs[Keys.AUTO_PLAY_NEXT] = autoPlayNext
            prefs[Keys.PREF_AUDIO_LANG] = audioLang
            prefs[Keys.PREF_SUB_LANG] = subLang
            prefs[Keys.DOUBLE_TAP_SEEK] = seekSeconds
        }
    }

    /**
     * Brings this device in line with what the profile saved on the server (the web app, another phone): only the
     * four preferences the server stores are touched; device-only settings (seek seconds, subtitle size) stay.
     */
    /** Fields the server left unset (null) keep this device's value. */
    suspend fun applyServerPreferences(autoSkipIntro: Boolean?, autoPlayNext: Boolean?, audioLang: String?, subLang: String?) {
        dataStore.edit { prefs ->
            autoSkipIntro?.let { prefs[Keys.AUTO_SKIP_INTRO] = it }
            autoPlayNext?.let { prefs[Keys.AUTO_PLAY_NEXT] = it }
            audioLang?.takeIf { it.isNotBlank() }?.let { prefs[Keys.PREF_AUDIO_LANG] = it }
            subLang?.takeIf { it.isNotBlank() }?.let { prefs[Keys.PREF_SUB_LANG] = it }
        }
    }

    suspend fun setSubtitleScale(scale: Float) {
        dataStore.edit { prefs ->
            prefs[Keys.SUBTITLE_SCALE] = scale
        }
    }

    suspend fun clearSession() {
        dataStore.edit { prefs ->
            prefs.remove(Keys.ACTIVE_USERNAME)
            prefs.remove(Keys.ACTIVE_PROFILE_ID)
            prefs.remove(Keys.ACTIVE_PROFILE_NAME)
            prefs.remove(Keys.IS_KIDS_MODE)
        }
    }
}
