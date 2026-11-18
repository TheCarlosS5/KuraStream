import { test, expect } from '@playwright/test';

test('prepared secondary audio keeps native range seeking; legacy secondary audio uses remux', async ({ page }) => {
  await page.goto('/');
  const result = await page.evaluate(async () => {
    const { isDirectPlayable } = await import('/player.js');
    const legacy = {
      filepath: 'Anime/demo.mp4', video_codec: 'h264',
      audio_tracks: [{ track_number: 0 }, { track_number: 1 }],
    };
    const prepared = structuredClone(legacy);
    prepared.filepath = 'Prepared/demo/episodes/main.mp4';
    prepared.audio_tracks[1].prepared_profile = 'h264-aac-stereo-v1';
    prepared.audio_tracks[1].prepared_path = 'Prepared/demo/episodes/audio1.mp4';
    return {
      legacyDefault: isDirectPlayable(legacy, 0),
      legacySecondary: isDirectPlayable(legacy, 1),
      preparedSecondary: isDirectPlayable(prepared, 1),
      unknownTrack: isDirectPlayable(prepared, 2),
      tenBit: isDirectPlayable({ ...prepared, bit_depth: 10 }, 1),
      incompatibleVideo: isDirectPlayable({ ...prepared, video_codec: 'hevc' }, 1),
      legacyNullMetadata: isDirectPlayable({ ...legacy, audio_tracks: [null, 'jpn'] }, 1),
    };
  });
  expect(result).toEqual({
    legacyDefault: true, legacySecondary: false, preparedSecondary: true,
    unknownTrack: false, tenBit: false, incompatibleVideo: false, legacyNullMetadata: false,
  });
});
