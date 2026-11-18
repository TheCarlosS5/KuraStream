/**
 * KuraStream v2.0 - Core Theme & Accent Management
 * Handles Theme selection (Oscuro, Medianoche OLED, Claro, Automático)
 * and Accent color customization (6 curated palettes) with zero-flash persistence.
 */

const THEME_STORAGE_KEY = 'kurastream_theme';
const ACCENT_STORAGE_KEY = 'kurastream_accent';

export const THEMES = [
  { id: 'dark', name: 'Oscuro', desc: 'Índigo nocturno cinematográfico' },
  { id: 'midnight', name: 'Medianoche', desc: 'Negro puro optimizado para pantallas OLED' },
  { id: 'light', name: 'Claro', desc: 'Alto contraste diurno para lectura cómoda' },
  { id: 'auto', name: 'Automático', desc: 'Sigue la preferencia del sistema operativo' }
];

export const ACCENTS = [
  { id: 'indigo', name: 'Índigo', hex: '#818CF8', lightHex: '#4F46E5' },
  { id: 'teal', name: 'Cian', hex: '#2DD4BF', lightHex: '#0D9488' },
  { id: 'purple', name: 'Violeta', hex: '#A78BFA', lightHex: '#7C3AED' },
  { id: 'rose', name: 'Rosa', hex: '#FB7185', lightHex: '#E11D48' },
  { id: 'amber', name: 'Ámbar', hex: '#FBBF24', lightHex: '#B45309' },
  { id: 'emerald', name: 'Esmeralda', hex: '#34D399', lightHex: '#047857' }
];

export class ThemeManager {
  static #listeners = new Set();
  static #mediaQuery = null;

  /** Get the current theme setting ('dark' | 'midnight' | 'light' | 'auto') */
  static getTheme() {
    try {
      return localStorage.getItem(THEME_STORAGE_KEY) || 'dark';
    } catch {
      return 'dark';
    }
  }

  /**
   * Set and apply a theme.
   * @param {'dark' | 'midnight' | 'light' | 'auto'} theme
   */
  static setTheme(theme) {
    const validThemes = THEMES.map(t => t.id);
    const chosen = validThemes.includes(theme) ? theme : 'dark';

    try {
      if (chosen === 'dark') {
        localStorage.removeItem(THEME_STORAGE_KEY);
      } else {
        localStorage.setItem(THEME_STORAGE_KEY, chosen);
      }
    } catch {
      /* localStorage unavailable: apply for session */
    }

    const docEl = document.documentElement;
    docEl.setAttribute('data-theme', chosen);

    this.#updateThemeColorMeta();
    this.#notifyListeners();
  }

  /** Get the current accent color setting */
  static getAccent() {
    try {
      return localStorage.getItem(ACCENT_STORAGE_KEY) || 'indigo';
    } catch {
      return 'indigo';
    }
  }

  /**
   * Set and apply an accent color.
   * @param {string} accentId
   */
  static setAccent(accentId) {
    const validAccents = ACCENTS.map(a => a.id);
    const chosen = validAccents.includes(accentId) ? accentId : 'indigo';

    try {
      if (chosen === 'indigo') {
        localStorage.removeItem(ACCENT_STORAGE_KEY);
      } else {
        localStorage.setItem(ACCENT_STORAGE_KEY, chosen);
      }
    } catch {
      /* localStorage unavailable */
    }

    const docEl = document.documentElement;
    docEl.setAttribute('data-accent', chosen);

    this.#notifyListeners();
  }

  /** Determine effective theme accounting for system preferences */
  static getEffectiveTheme() {
    const current = this.getTheme();
    if (current === 'auto') {
      const prefersLight = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches;
      return prefersLight ? 'light' : 'dark';
    }
    return current;
  }

  /** Updates the mobile browser theme-color meta tag */
  static #updateThemeColorMeta() {
    let meta = document.querySelector('meta[name="theme-color"]');
    if (!meta) {
      meta = document.createElement('meta');
      meta.name = 'theme-color';
      document.head.appendChild(meta);
    }

    const effective = this.getEffectiveTheme();
    if (effective === 'midnight') {
      meta.content = '#000000';
    } else if (effective === 'light') {
      meta.content = '#F8FAFC';
    } else {
      meta.content = '#080A10';
    }
  }

  /** Subscribe to theme/accent changes */
  static onChange(callback) {
    this.#listeners.add(callback);
    return () => this.#listeners.delete(callback);
  }

  static #notifyListeners() {
    const detail = {
      theme: this.getTheme(),
      effectiveTheme: this.getEffectiveTheme(),
      accent: this.getAccent()
    };
    this.#listeners.forEach(cb => {
      try { cb(detail); } catch (e) { console.warn('Theme listener error:', e); }
    });
  }

  /** Initialize runtime listeners (e.g. system theme changes) */
  static init() {
    const theme = this.getTheme();
    const accent = this.getAccent();
    const docEl = document.documentElement;

    docEl.setAttribute('data-theme', theme);
    docEl.setAttribute('data-accent', accent);
    this.#updateThemeColorMeta();

    if (window.matchMedia) {
      this.#mediaQuery = window.matchMedia('(prefers-color-scheme: light)');
      const handleMediaChange = () => {
        if (this.getTheme() === 'auto') {
          this.#updateThemeColorMeta();
          this.#notifyListeners();
        }
      };
      if (typeof this.#mediaQuery.addEventListener === 'function') {
        this.#mediaQuery.addEventListener('change', handleMediaChange);
      } else if (typeof this.#mediaQuery.addListener === 'function') {
        this.#mediaQuery.addListener(handleMediaChange);
      }
    }
  }
}
