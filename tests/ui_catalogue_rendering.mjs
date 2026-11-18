import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

// Evaluate the real renderers without starting the app or making API requests.
const source = fs.readFileSync(new URL('../frontend/js/main.js', import.meta.url), 'utf8');
assert.ok(!/setProperty\('--accent-(?:color|hover|glow)'/.test(source), 'Artwork must not override semantic action colors');
const names = ['handleArtworkError', 'cssUrl', 'applyDynamicBackgrounds', 'escapeHtml', 'escapeHtmlAttribute', 'genreLabel', 'showGenreList', 'calendarCardMeta', 'catalogueImageUrl', 'setupCatalogueActions', 'renderBillboardHero', 'renderContinueWatching', 'createShowCardHTML', 'renderCardSkeletonGrid', 'isUntranslatedEnglishSynopsis', 'formatRuntime', 'episodeListOptions', 'renderEpisodeList', 'showEpisodeDetails', 'loadShowDetails', 'loadCatalog', 'renderLoadErrorState', 'renderMyListView', 'renderHistoryView', 'renderStatsView', 'loadPopularSidebar', 'calendarItems', 'calendarTime', 'renderCalendarDay', 'openRandomAnimeModal'];
const loggedErrors = [];
const trackedConsole = {
  ...console,
  error(...args) {
    loggedErrors.push(args.map(a => (a instanceof Error ? a.stack || a.message : String(a))).join(' '));
    console.error(...args);
  }
};
const context = vm.createContext({ URL, console: trackedConsole, AuthManager: { langPrefKey: kind => `kura_pref_${kind}_lang:test`, isSpoilerFree: () => false, prefKey: name => `kura_${name}:test` } });
// core/http.js is an import of main.js; run the real module in the same context.
vm.runInContext(fs.readFileSync(new URL('../frontend/js/core/http.js', import.meta.url), 'utf8').replace(/^export /gm, ''), context);
vm.runInContext(fs.readFileSync(new URL('../frontend/js/player/tracks.js', import.meta.url), 'utf8').replace(/^export /gm, ''), context);
vm.runInContext("var catalogLoad = null; var catalogLoadedAt = 0; var catalogToken = null; var navigationGeneration = 0; var calendarOnlyLibrary = false; var CALENDAR_UNSCHEDULED = 'TBA';", context);
for (const name of names) {
  const body = source.match(new RegExp(`(?:export )?(?:async )?function ${name}\\([^\\n]*\\{[\\s\\S]*?^\\}`, 'm'));
  assert.ok(body, `Missing ${name}`);
  vm.runInContext(body[0].replace(/^export /, ''), context);
}
const hostile = `<script>alert('x')</script>" onerror="alert(1)&`;
const id = `id/'\"<>&?=#`;
assert.equal(context.escapeHtml(2026), '2026');
assert.equal(context.escapeHtml(null), '');
assert.equal(context.escapeHtmlAttribute(`"'&<>`), '&quot;&#039;&amp;&lt;&gt;');
const show = { id, title: hostile, year: hostile, rating: '8.5', genres: hostile, synopsis: hostile, poster_path: hostile, backdrop_path: hostile };
const episode = { id, episode_id: id, episode_number: hostile, season_number: hostile, title: hostile, episode_title: hostile, show_title: hostile, synopsis: hostile, thumbnail_path: hostile, progress_seconds: 30, duration: 120 };
const target = { innerHTML: '' };
context.renderEpisodeList([episode], target);
for (const markup of [context.renderBillboardHero(show), context.renderContinueWatching([episode]), context.createShowCardHTML(show), target.innerHTML]) {
  assert.ok(!markup.includes('<script>'), 'Metadata must remain text');
  assert.ok(!markup.includes('" onerror="'), 'Metadata must not create attributes');
  assert.ok(!markup.includes('onclick='), 'No dynamic inline JavaScript');
  assert.ok(markup.includes('&lt;script&gt;'), 'Escaped metadata must remain visible');
}
assert.ok(context.renderBillboardHero(show).includes('#/show/id%2F&#039;%22%3C%3E%26%3F%3D%23'));
assert.ok(context.renderContinueWatching([episode]).includes('#/player/id%2F&#039;%22%3C%3E%26%3F%3D%23'));
assert.ok(target.innerHTML.includes('data-episode-id="id/&#039;&quot;&lt;&gt;&amp;?=#"'));
for (const url of ['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'vbscript:msgbox(1)']) {
  assert.equal(context.catalogueImageUrl(url), '', 'Reject executable URL schemes');
}
assert.equal(context.catalogueImageUrl('/poster.jpg?a=1&b=2'), '/poster.jpg?a=1&b=2');
assert.equal(context.catalogueImageUrl('https://example.com/poster.jpg'), 'https://example.com/poster.jpg');

const movieOptions = context.episodeListOptions({ media_type: 'movie', title: 'KS Film' });
assert.equal(movieOptions.movie, true);
context.renderEpisodeList([{ id: 'film_movie', title: 'Capítulo 1', episode_number: 1, duration: 5400 }], target, '', {}, movieOptions);
assert.ok(target.innerHTML.includes('KS Film') && target.innerHTML.includes('Película'));
assert.ok(!target.innerHTML.includes('Capítulo 1') && !target.innerHTML.includes('Episodio 1'));
context.renderEpisodeList([], target, '', {}, movieOptions);
assert.ok(target.innerHTML.includes('El archivo de esta película no está en la biblioteca.'));

const handlers = {};
let selectedEpisode;
context.document = { addEventListener: (name, handler) => { handlers[name] = handler; } };
context.window = { location: { hash: '' }, showEpisodeDetails: value => { selectedEpisode = value; } };
context.setupCatalogueActions();
const route = '#/show/' + encodeURIComponent(id);
handlers.click({ target: { closest: selector => {
  if (selector === '[data-reveal-episode-id]') return null; // spoiler-free "Mostrar detalles" button
  assert.equal(selector, '[data-catalogue-route], .episode-item[data-episode-id]', 'Do not activate unrelated data-episode-id controls');
  return { dataset: { catalogueRoute: route } };
} } });
assert.equal(context.window.location.hash, route);
handlers.click({ target: { closest: () => ({ dataset: { episodeId: id } }) } });
assert.equal(selectedEpisode, id, 'Episode cards must still open the details modal');
const elements = new Map();
const element = () => {
  const attrs = Object.create(null);
  const classListSet = new Set();
  return {
    innerHTML: '',
    textContent: '',
    value: '',
    style: {
      removeProperty() {},
      display: '',
      borderColor: '',
      color: '',
      backgroundImage: '',
      backgroundColor: '',
      background: '',
      backgroundSize: '',
      backgroundPosition: '',
      position: '',
      inset: '',
      width: '',
      height: '',
      objectFit: '',
      opacity: '',
      pointerEvents: ''
    },
    dataset: {},
    classList: {
      add(...tokens) { tokens.forEach(t => classListSet.add(t)); },
      remove(...tokens) { tokens.forEach(t => classListSet.delete(t)); },
      contains(t) { return classListSet.has(t); },
      toggle(t, force) {
        if (force === undefined) {
          if (classListSet.has(t)) { classListSet.delete(t); return false; }
          classListSet.add(t); return true;
        }
        if (force) { classListSet.add(t); return true; }
        classListSet.delete(t); return false;
      }
    },
    remove() {},
    querySelectorAll: () => [],
    querySelector: () => null,
    insertAdjacentElement() {},
    addEventListener() {},
    setAttribute(name, value) {
      attrs[String(name).toLowerCase()] = String(value);
    },
    getAttribute(name) {
      const key = String(name).toLowerCase();
      return Object.prototype.hasOwnProperty.call(attrs, key) ? attrs[key] : null;
    },
    hasAttribute(name) {
      const key = String(name).toLowerCase();
      return Object.prototype.hasOwnProperty.call(attrs, key);
    },
    removeAttribute(name) {
      const key = String(name).toLowerCase();
      delete attrs[key];
    }
  };
};
context.document.documentElement = element();
context.document.body = element();
context.document.getElementById = key => {
  if (!elements.has(key)) elements.set(key, element());
  return elements.get(key);
};
context.currentShowEpisodes = [{ ...episode, audio_tracks: [{ title: hostile, language: hostile }], subtitle_tracks: [{ title: hostile, language: hostile }] }];
context.location = { hash: '' };
context.showEpisodeDetails(id);
for (const key of ['ep-detail-audio', 'ep-detail-subtitles']) {
  assert.ok(!elements.get(key).innerHTML.includes('<script>'), 'Episode track metadata must remain text');
}
elements.get('ep-detail-play-btn').onclick();
assert.equal(context.location.hash, '#/player/' + encodeURIComponent(id));
context.document.querySelector = () => element();
context.document.createElement = element;
context.localStorage = { getItem: () => null };
context.fetch = async url => {
  const href = String(url);
  if (href.includes('/api/comments')) {
    return { ok: true, json: async () => ({ comments: [] }) };
  }
  if (href.includes('/api/favorites/check')) {
    return { ok: true, json: async () => ({ favorited: false }) };
  }
  return {
    ok: true,
    json: async () => ({
      show: { ...show, rating: 8.5, cast_members: [{ character: hostile, name: hostile }] },
      episodes: [episode]
    })
  };
};
context.loadShowComments = async () => {};
const loadPopularSidebar = context.loadPopularSidebar;
context.loadPopularSidebar = async () => {};
await context.loadShowDetails(id);
assert.equal(loggedErrors.length, 0, `Unexpected errors logged during loadShowDetails: ${loggedErrors.join('; ')}`);
assert.equal(typeof elements.get('detail-favorite-btn').onclick, 'function', 'Favorite button must be wired with a click handler');
assert.equal(elements.get('detail-favorite-icon').getAttribute('fill'), 'none', 'Favorite icon fill attribute must reflect unfavorited state');
assert.equal(elements.get('detail-favorite-text').textContent, 'Añadir a mi Lista', 'Favorite text must reflect unfavorited state');
assert.equal(elements.get('detail-title').textContent, show.title, 'Show title must be set after details load');
assert.equal(elements.get('detail-synopsis').textContent, show.synopsis, 'Show synopsis must be set after details load');
assert.equal(typeof elements.get('btn-submit-comment').onclick, 'function', 'Comment submit button must be wired with a click handler');
for (const key of ['detail-cast', 'detail-meta-badges', 'season-tabs']) {
  const markup = elements.get(key).innerHTML;
  assert.ok(markup.includes('&lt;script&gt;'), `${key} should retain escaped metadata`);
  assert.ok(!markup.includes('<script>'), `${key} must not inject HTML`);
}
context.getUserAndProfile = () => ({ activeUser: 'test', profileName: 'Principal', isGuest: false, hasProfile: true, token: 'fixture' });
context.mylistSortValue = 'recent';
context.fetch = async () => ({ ok: true, json: async () => [{ ...show, rating: 8.5 }] });
await context.renderMyListView();
await loadPopularSidebar('other');
context.fetch = async () => ({ ok: true, json: async () => [episode] });
await context.renderHistoryView();
context.calendarDataCache = { Monday: [{ ...show, cover_image: hostile, library_show_id: id, in_library: true, episode: hostile, studio: hostile, airing_at: 1 }] };
context.renderCalendarDay('Monday');
context.setInterval = fn => setInterval(fn, 1);
context.clearInterval = clearInterval;
context.setTimeout = fn => setTimeout(fn, 0);
context.fetch = async url => ({ ok: true, json: async () => url.endsWith('/random') ? { show } : [show] });
await context.openRandomAnimeModal();
const failures = [];
for (const key of ['mylist-grid', 'detail-popular-sidebar', 'history-list', 'calendar-grid-content', 'random-card-body']) {
  const markup = elements.get(key)?.innerHTML || '';
  if (!markup.includes('&lt;script&gt;') || markup.includes('<script>') || markup.includes('" onerror="') || markup.includes('onclick=')) failures.push(key);
}
assert.deepEqual(failures, [], 'All catalogue views must escape metadata and avoid inline event values');

// A failed request is an error message with the right action, never "your list is empty".
context.openAuthModal = () => {};
const list = () => elements.get('mylist-grid').innerHTML;
context.fetch = async () => { throw new TypeError('Failed to fetch'); };
await context.renderMyListView();
assert.ok(list().includes('Sin conexión') && list().includes('data-action="retry-load"') && !list().includes('Tu lista está vacía'), 'offline is not an empty list');
context.fetch = async () => ({ ok: false, status: 500, json: async () => ({ error: 'boom' }) });
await context.renderMyListView();
assert.ok(list().includes('No se pudo cargar') && list().includes('boom') && !list().includes('Tu lista está vacía'), 'a server error is not an empty list');
context.fetch = async () => ({ ok: false, status: 401, json: async () => ({ error: 'Acceso denegado' }) });
await context.renderMyListView();
assert.ok(list().includes('Tu sesión terminó') && list().includes('data-action="login-again"') && !list().includes('data-action="retry-load"'), 'an expired session asks to sign in, with no pointless retry');
context.fetch = async () => ({ ok: true, json: async () => [] });
await context.renderMyListView();
assert.ok(list().includes('Tu lista está vacía'), 'a genuinely empty list still says so');
context.fetch = async () => { throw new TypeError('Failed to fetch'); };
await context.renderHistoryView();
assert.ok(elements.get('history-list').innerHTML.includes('Sin conexión') && !elements.get('history-list').innerHTML.includes('despejado'), 'history failure is not an empty history');
assert.equal(loggedErrors.length, 0, `Unexpected errors logged during catalogue tests: ${loggedErrors.join('; ')}`);
// Exercise the capture-phase fallback, including hero backdrop -> poster -> KS.
context.HTMLImageElement = class {
  constructor(src, fallback, poster) {
    this.src = src;
    this.dataset = { fallbackSrc: fallback };
    this.poster = poster;
    this.assignments = [];
    this.classList = { add() {} };
  }
  getAttribute(name) { return name === 'data-poster-fallback' ? this.poster : null; }
  removeAttribute() { this.poster = null; }
  closest() { return null; }
};
context.document.baseURI = 'https://kurastream.online/';
const placeholder = '/assets/illustrations/poster_placeholder.svg';
const brokenPoster = new context.HTMLImageElement('https://kurastream.online/broken.jpg', placeholder);
context.handleArtworkError({ target: brokenPoster });
assert.equal(brokenPoster.src, placeholder);
// Browser img.src resolves relative values to absolute URLs: do not reload a failing placeholder forever.
brokenPoster.src = new URL(placeholder, context.document.baseURI).href;
context.handleArtworkError({ target: brokenPoster });
assert.equal(brokenPoster.src, new URL(placeholder, context.document.baseURI).href);
const hero = new context.HTMLImageElement('https://kurastream.online/broken-bg.jpg', placeholder, '/broken-poster.jpg');
context.handleArtworkError({ target: hero });
assert.equal(hero.src, '/broken-poster.jpg');
context.handleArtworkError({ target: hero });
assert.equal(hero.src, placeholder);
context.handleArtworkError({ target: {} });
for (const file of ['poster', 'backdrop']) {
  const svg = fs.readFileSync(new URL(`../frontend/assets/illustrations/${file}_placeholder.svg`, import.meta.url), 'utf8');
  assert.ok(svg.includes('data:image/png;base64,'), 'Fallback must embed the actual KS logo without a second network request');
}

console.log('Catalogue hostile metadata and navigation regressions passed');
