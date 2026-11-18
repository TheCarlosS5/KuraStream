package com.kurastream.app.core.network

import com.kurastream.app.BuildConfig

object KuraServer {
    val URL: String = BuildConfig.DEFAULT_SERVER_URL
    val isProduction: Boolean = URL == "https://kurastream.online"
    val ID: String = if (isProduction) "kurastream.online" else "development:$URL"

    fun isOfficial(url: String?): Boolean = url?.trimEnd('/') == URL
}
