package com.kurastream.app.core.player

import android.media.MediaCodecInfo
import android.media.MediaCodecList
import android.media.MediaFormat

/** Which video streams this device can decode without help from the server. */
fun interface VideoDecoderSupport {
    fun canDecode(codec: String, bitDepth: Int): Boolean

    /**
     * Whether the device has a decoder for this audio codec. An unsupported audio track does not fail in ExoPlayer:
     * the video simply plays without sound, so it has to be known before choosing the raw file.
     */
    fun canDecodeAudio(codec: String): Boolean = true

    companion object {
        /** Nothing is assumed decodable: the server converts everything (the behaviour before direct play). */
        val None = VideoDecoderSupport { _, _ -> false }
    }
}

/**
 * Asks Android's codec list instead of guessing: a phone with a hardware HEVC decoder plays HEVC MKV files
 * straight from the server (no ffmpeg), while one without it keeps asking the server for H.264.
 */
object DeviceVideoDecoders : VideoDecoderSupport {

    private val cache = HashMap<String, Boolean>()

    @Synchronized
    override fun canDecode(codec: String, bitDepth: Int): Boolean {
        val key = "${codec.lowercase().trim()}/$bitDepth"
        return cache.getOrPut(key) {
            try {
                query(codec.lowercase().trim(), bitDepth)
            } catch (_: Exception) {
                false
            }
        }
    }

    @Synchronized
    override fun canDecodeAudio(codec: String): Boolean {
        val name = codec.lowercase().trim()
        if (name.isEmpty() || name in UNIVERSAL_AUDIO) return true
        val mime = OPTIONAL_AUDIO_MIMES[name] ?: return false
        return cache.getOrPut("audio/$name") {
            try {
                MediaCodecList(MediaCodecList.REGULAR_CODECS).codecInfos.any { info ->
                    !info.isEncoder && info.supportedTypes.any { it.equals(mime, ignoreCase = true) }
                }
            } catch (_: Exception) {
                false
            }
        }
    }

    /** Decoders every Android version this app supports ships with. */
    private val UNIVERSAL_AUDIO = setOf("aac", "mp3", "opus", "vorbis", "flac", "pcm_s16le", "pcm_s24le")

    /** Dolby and ALAC decoders are licensed per device: many phones (and most custom ROMs) have none. */
    private val OPTIONAL_AUDIO_MIMES = mapOf(
        "ac3" to MediaFormat.MIMETYPE_AUDIO_AC3,
        "eac3" to MediaFormat.MIMETYPE_AUDIO_EAC3,
        "alac" to "audio/alac"
    )

    private fun query(codec: String, bitDepth: Int): Boolean {
        val mime = mimeFor(codec) ?: return false
        val tenBit = bitDepth > 8
        val infos = MediaCodecList(MediaCodecList.REGULAR_CODECS).codecInfos.filter { info ->
            !info.isEncoder && info.supportedTypes.any { it.equals(mime, ignoreCase = true) }
        }
        if (infos.isEmpty()) return false
        if (!tenBit) return true   // every decoder for the type handles the 8-bit base profiles
        val profile = tenBitProfile(mime) ?: return false
        return infos.any { info ->
            info.getCapabilitiesForType(mime).profileLevels.any { it.profile == profile }
        }
    }

    private fun mimeFor(codec: String): String? = when (codec) {
        "h264", "avc", "avc1" -> MediaFormat.MIMETYPE_VIDEO_AVC
        "hevc", "h265", "hvc1", "hev1" -> MediaFormat.MIMETYPE_VIDEO_HEVC
        "vp9" -> MediaFormat.MIMETYPE_VIDEO_VP9
        "av1" -> MediaFormat.MIMETYPE_VIDEO_AV1
        else -> null
    }

    private fun tenBitProfile(mime: String): Int? = when (mime) {
        MediaFormat.MIMETYPE_VIDEO_AVC -> MediaCodecInfo.CodecProfileLevel.AVCProfileHigh10
        MediaFormat.MIMETYPE_VIDEO_HEVC -> MediaCodecInfo.CodecProfileLevel.HEVCProfileMain10
        MediaFormat.MIMETYPE_VIDEO_VP9 -> MediaCodecInfo.CodecProfileLevel.VP9Profile2
        MediaFormat.MIMETYPE_VIDEO_AV1 -> MediaCodecInfo.CodecProfileLevel.AV1ProfileMain10
        else -> null
    }
}
