package com.kurastream.app.core.preferences

import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.emptyPreferences
import androidx.datastore.preferences.core.mutablePreferencesOf
import androidx.datastore.preferences.core.stringPreferencesKey
import com.kurastream.app.core.network.KuraServer
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class FixedServerPreferencesTest {
    private class MemoryStore(initial: Preferences = emptyPreferences()) : DataStore<Preferences> {
        override val data = MutableStateFlow(initial)

        override suspend fun updateData(transform: suspend (Preferences) -> Preferences): Preferences {
            return transform(data.value).also { data.value = it }
        }
    }

    @Test
    fun freshInstallConnectsWithoutServerSetup() = runTest {
        val source = KuraPreferencesDataSource(MemoryStore())
        assertEquals(KuraServer.URL, source.preferencesFlow.first().activeServerUrl)
        source.initializeOfficialServer()
        assertEquals(KuraServer.ID, source.preferencesFlow.first().activeServerId)
        assertFalse(source.initializeOfficialServer())
    }

    @Test
    fun previousCustomServerCannotLeakItsSessionIntoTheConfiguredServer() = runTest {
        val source = KuraPreferencesDataSource(MemoryStore(mutablePreferencesOf(
            stringPreferencesKey("active_server_url") to "https://old-server.example",
            stringPreferencesKey("active_server_id") to "old-server",
            stringPreferencesKey("active_username") to "old-user",
            stringPreferencesKey("active_profile_id") to "old-profile"
        )))
        assertNull(source.preferencesFlow.first().activeProfileId)
        assertTrue(source.initializeOfficialServer())
        val prefs = source.preferencesFlow.first()
        assertEquals(KuraServer.URL, prefs.activeServerUrl)
        assertEquals(KuraServer.ID, prefs.activeServerId)
        assertNull(prefs.activeUsername)
        assertNull(prefs.activeProfileId)
    }

    @Test
    fun existingSessionOnConfiguredServerKeepsItsTokenNamespaceAndProfile() = runTest {
        val source = KuraPreferencesDataSource(MemoryStore(mutablePreferencesOf(
            stringPreferencesKey("active_server_url") to "${KuraServer.URL}/",
            stringPreferencesKey("active_server_id") to "existing-id",
            stringPreferencesKey("active_profile_id") to "profile"
        )))
        assertFalse(source.initializeOfficialServer())
        assertEquals("existing-id", source.preferencesFlow.first().activeServerId)
        assertEquals("profile", source.preferencesFlow.first().activeProfileId)
        try {
            source.setActiveServer("other", "https://other.example")
            throw AssertionError("A custom server must be rejected")
        } catch (_: IllegalArgumentException) {
            assertEquals(KuraServer.URL, source.preferencesFlow.first().activeServerUrl)
        }
    }
}
