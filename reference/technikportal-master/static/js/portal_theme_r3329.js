/* NETSTYLE_TECHNIKPORTAL_R3_3_29_THEME_RUNTIME */
/* R3.3.29 R11 – isolated branding persistence + custom personal theme controls */
(() => {
  "use strict";

  const q = (root, selector) => root ? root.querySelector(selector) : null;
  const qa = (root, selector) => root ? Array.from(root.querySelectorAll(selector)) : [];
  const clone = (value) => JSON.parse(JSON.stringify(value));
  const HEX = /^#[0-9A-F]{6}$/i;
  const PALETTE_KEYS = [
    "primary", "accent", "link", "nav_bg", "nav_text", "nav_active_bg", "nav_active_text",
    "button_primary_bg", "button_primary_text", "button_primary_hover",
    "button_secondary_bg", "button_secondary_text", "button_secondary_border",
    "heading", "text", "text_secondary", "surface_page", "surface_card", "surface_raised", "border", "focus"
  ];

  function hexRgb(hex) {
    const value = String(hex || "").trim().replace("#", "");
    if (value.length !== 6) return [0, 0, 0];
    return [0, 2, 4].map((i) => parseInt(value.slice(i, i + 2), 16));
  }
  function rgbHex(rgb) {
    return "#" + rgb.map((v) => Math.max(0, Math.min(255, Math.round(v))).toString(16).padStart(2, "0")).join("").toUpperCase();
  }
  function mixHex(a, b, ratio) {
    const aa = hexRgb(a), bb = hexRgb(b);
    return rgbHex(aa.map((v, i) => v * (1 - ratio) + bb[i] * ratio));
  }
  function srgb(v) {
    v /= 255;
    return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
  }
  function luminance(hex) {
    const [r, g, b] = hexRgb(hex);
    return 0.2126 * srgb(r) + 0.7152 * srgb(g) + 0.0722 * srgb(b);
  }
  function contrastRatio(a, b) {
    const la = luminance(a), lb = luminance(b);
    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
  }
  function contrastText(bg) {
    return contrastRatio(bg, "#FFFFFF") >= contrastRatio(bg, "#0B1220") ? "#FFFFFF" : "#0B1220";
  }
  function effectiveMode() {
    const mode = document.documentElement.dataset.themeMode || "system";
    const systemDark = window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches;
    return mode === "dark" || (mode === "system" && systemDark) ? "dark" : "light";
  }
  function setPaletteCss(palette) {
    if (!palette || !palette.light || !palette.dark) return;
    const root = document.documentElement.style;
    ["light", "dark"].forEach((mode) => {
      PALETTE_KEYS.forEach((key) => {
        const value = palette[mode][key];
        if (HEX.test(value || "")) root.setProperty(`--ns-${mode}-${key.replaceAll("_", "-")}`, value.toUpperCase());
      });
    });
    window.requestAnimationFrame(syncBrowserThemeColor);
  }
  function syncBrowserThemeColor() {
    const meta = document.getElementById("portal-theme-color");
    if (!meta) return;
    const styles = getComputedStyle(document.documentElement);
    const color = styles.getPropertyValue("--portal-bg").trim() || (effectiveMode() === "dark" ? "#07111F" : "#F5F8FC");
    meta.setAttribute("content", color);
  }

  function initUserMenu() {
    document.querySelectorAll("[data-user-menu]").forEach((root) => {
      const trigger = q(root, "[data-user-menu-trigger]");
      const menu = q(root, "[data-user-menu-dropdown]");
      if (!trigger || !menu) return;
      const close = () => { menu.hidden = true; trigger.setAttribute("aria-expanded", "false"); };
      const open = () => { menu.hidden = false; trigger.setAttribute("aria-expanded", "true"); };
      trigger.addEventListener("click", (event) => { event.stopPropagation(); menu.hidden ? open() : close(); });
      document.addEventListener("click", (event) => { if (!root.contains(event.target)) close(); });
      document.addEventListener("keydown", (event) => { if (event.key === "Escape") { close(); trigger.focus(); } });
    });
  }

  function initPersonalThemePreview() {
    const form = q(document, "[data-personal-settings-form]");
    // The preview must never run on other admin forms (e.g. email `id_modus`).
    if (!form) return;
    const reduce = document.getElementById("id_bewegung_reduziert");
    const radioValue = (name, fallback) => {
      const checked = q(form, `input[name="${name}"]:checked`);
      if (checked) return checked.value;
      const select = document.getElementById(`id_${name}`);
      return select && "value" in select ? select.value : fallback;
    };
    const syncChoiceCards = () => {
      qa(form, "[data-settings-choice]").forEach((card) => {
        const input = q(card, 'input[type="radio"]');
        card.classList.toggle("is-selected", Boolean(input && input.checked));
      });
    };
    const modeFields = qa(form, 'input[name="modus"]');
    const colorFields = qa(form, 'input[name="farbdarstellung"]');
    const densityFields = qa(form, 'input[name="dichte"]');
    const legacyMode = q(form, "#id_modus");
    const legacyColor = q(form, "#id_farbdarstellung");
    const legacyDensity = q(form, "#id_dichte");
    if (!modeFields.length && !colorFields.length && !densityFields.length && !legacyMode && !legacyColor && !legacyDensity && !reduce) return;

    const apply = () => {
      const mode = radioValue("modus", "system");
      const color = radioValue("farbdarstellung", "unternehmen");
      const density = radioValue("dichte", "standard");
      document.documentElement.dataset.themeMode = ({hell: "light", dunkel: "dark", system: "system"})[mode] || "system";
      document.documentElement.dataset.colorMode = color || "unternehmen";
      document.documentElement.dataset.density = density || "standard";
      if (reduce) reduce.checked ? document.documentElement.dataset.reduceMotion = "1" : delete document.documentElement.dataset.reduceMotion;
      syncChoiceCards();
      syncBrowserThemeColor();
    };

    [...modeFields, ...colorFields, ...densityFields].forEach((field) => field.addEventListener("change", apply));
    [legacyMode, legacyColor, legacyDensity].filter((field) => field && field.matches && field.matches("select")).forEach((field) => field.addEventListener("change", apply));
    if (reduce) reduce.addEventListener("change", apply);
    apply();
  }

  function initLogoDropzones() {
    qa(document, "[data-logo-dropzone]").forEach((zone) => {
      const variant = zone.dataset.logoDropzone || "light";
      const input = q(zone, 'input[type="file"]');
      const fileLabel = q(zone, `[data-logo-file="${variant}"]`);
      const preview = q(document, `[data-logo-preview="${variant}"]`);
      const chooseButtons = qa(zone, `[data-logo-choose="${variant}"]`);
      if (!input) return;
      let objectUrl = null;
      const choose = (event) => { if (event) { event.preventDefault(); event.stopPropagation(); } input.click(); };
      const show = () => {
        const file = input.files && input.files[0];
        if (fileLabel) fileLabel.textContent = file ? `${file.name} · bereit zum Speichern` : fileLabel.dataset.emptyText || "Noch keine Datei ausgewählt";
        if (!file || !preview) return;
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = URL.createObjectURL(file);
        preview.innerHTML = "";
        const image = document.createElement("img");
        image.alt = variant === "dark" ? "Vorschau des neuen Dark-Mode-Logos" : "Vorschau des neuen Standardlogos";
        image.src = objectUrl;
        preview.appendChild(image);
      };
      chooseButtons.forEach((button) => button.addEventListener("click", choose));
      zone.addEventListener("click", (event) => { if (!event.target.closest("button, input, a")) choose(event); });
      ["dragenter", "dragover"].forEach((name) => zone.addEventListener(name, (event) => { event.preventDefault(); zone.classList.add("is-dragover"); }));
      ["dragleave", "drop"].forEach((name) => zone.addEventListener(name, (event) => { event.preventDefault(); zone.classList.remove("is-dragover"); }));
      zone.addEventListener("drop", (event) => {
        if (!event.dataTransfer || !event.dataTransfer.files.length) return;
        const dt = new DataTransfer(); dt.items.add(event.dataTransfer.files[0]); input.files = dt.files;
        input.dispatchEvent(new Event("change", {bubbles: true}));
      });
      zone.addEventListener("keydown", (event) => { if (event.key === "Enter" || event.key === " ") choose(event); });
      input.addEventListener("change", show);
      window.addEventListener("beforeunload", () => { if (objectUrl) URL.revokeObjectURL(objectUrl); }, {once: true});
    });
  }

  function readJsonScript(id, fallback) {
    const node = document.getElementById(id);
    if (!node) return clone(fallback);
    try { return JSON.parse(node.textContent); } catch (_) { return clone(fallback); }
  }

  function initBrandingEditor() {
    const form = q(document, "[data-branding-form]");
    if (!form) return;
    const hidden = document.getElementById("id_branding_palette_json");
    if (!hidden) return;
    const presetsRaw = readJsonScript("branding-presets-data", []);
    const presets = Object.fromEntries(presetsRaw.map((item) => [item.code, item.palette]));
    let palette = readJsonScript("branding-current-palette", {light: {}, dark: {}});
    let editMode = "light";
    let advanced = false;

    const legacyPrimary = document.getElementById("id_primaerfarbe");
    const legacyAccent = document.getElementById("id_akzentfarbe");
    const legacySidebar = document.getElementById("id_sidebarfarbe");

    const writeHidden = () => {
      hidden.value = JSON.stringify(palette);
      if (legacyPrimary) legacyPrimary.value = palette.light.primary;
      if (legacyAccent) legacyAccent.value = palette.light.accent;
      if (legacySidebar) legacySidebar.value = palette.light.nav_bg;
    };

    const syncFields = () => {
      qa(form, "[data-palette-token]").forEach((input) => {
        const mode = input.dataset.paletteMode, key = input.dataset.paletteToken;
        const value = palette[mode] && palette[mode][key];
        if (HEX.test(value || "")) input.value = value;
      });
      qa(form, "[data-palette-hex]").forEach((code) => {
        const [mode, key] = code.dataset.paletteHex.split(".");
        code.textContent = palette[mode][key];
      });
      ["primary", "accent", "nav_bg"].forEach((key) => {
        const swatch = q(form, `[data-custom-swatch="${key}"]`);
        if (swatch) swatch.style.background = palette.light[key];
      });
      qa(form, "[data-branding-preset]").forEach((card) => {
        const radio = q(card, 'input[type="radio"]');
        card.classList.toggle("is-selected", Boolean(radio && radio.checked));
      });
      writeHidden();
      setPaletteCss(palette);
      syncPreview();
      syncContrast();
    };

    const syncPreview = () => {
      const preview = q(form, "[data-branding-preview]");
      if (!preview) return;
      const mode = preview.dataset.previewMode || "light";
      const p = palette[mode];
      preview.style.setProperty("--pv-page", p.surface_page);
      preview.style.setProperty("--pv-card", p.surface_card);
      preview.style.setProperty("--pv-raised", p.surface_raised);
      preview.style.setProperty("--pv-border", p.border);
      preview.style.setProperty("--pv-heading", p.heading);
      preview.style.setProperty("--pv-text", p.text);
      preview.style.setProperty("--pv-muted", p.text_secondary);
      preview.style.setProperty("--pv-link", p.link);
      preview.style.setProperty("--pv-nav", p.nav_bg);
      preview.style.setProperty("--pv-nav-text", p.nav_text);
      preview.style.setProperty("--pv-nav-active", p.nav_active_bg);
      preview.style.setProperty("--pv-nav-active-text", p.nav_active_text);
      preview.style.setProperty("--pv-primary", p.button_primary_bg);
      preview.style.setProperty("--pv-primary-text", p.button_primary_text);
      preview.style.setProperty("--pv-secondary", p.button_secondary_bg);
      preview.style.setProperty("--pv-secondary-text", p.button_secondary_text);
      preview.style.setProperty("--pv-secondary-border", p.button_secondary_border);
    };

    const syncContrast = () => {
      qa(form, "[data-contrast]").forEach((badge) => {
        const [bgRef, fgRef] = badge.dataset.contrast.split(":");
        const [bm, bk] = bgRef.split("."), [fm, fk] = fgRef.split(".");
        const ratio = contrastRatio(palette[bm][bk], palette[fm][fk]);
        badge.textContent = ratio >= 4.5 ? `✓ ${ratio.toFixed(1)}:1` : ratio >= 3 ? `△ ${ratio.toFixed(1)}:1` : `⚠ ${ratio.toFixed(1)}:1`;
        badge.dataset.level = ratio >= 4.5 ? "good" : ratio >= 3 ? "warn" : "bad";
      });
    };

    const markIndividual = () => {
      const individual = q(form, 'input[name="farbprofil"][value="individuell"]');
      if (individual && !individual.checked) {
        individual.checked = true;
      }
    };

    qa(form, "[data-palette-token]").forEach((input) => input.addEventListener("input", () => {
      const mode = input.dataset.paletteMode, key = input.dataset.paletteToken;
      palette[mode][key] = input.value.toUpperCase();
      markIndividual();
      syncFields();
    }));

    qa(form, "[data-branding-preset]").forEach((card) => {
      const radio = q(card, 'input[type="radio"]');
      if (!radio) return;
      radio.addEventListener("change", () => {
        if (!radio.checked || radio.value === "individuell" || !presets[radio.value]) return syncFields();
        palette = clone(presets[radio.value]);
        syncFields();
      });
    });

    qa(form, "[data-palette-mode-button]").forEach((button) => button.addEventListener("click", () => {
      editMode = button.dataset.paletteModeButton;
      qa(form, "[data-palette-mode-button]").forEach((x) => { x.classList.toggle("is-active", x === button); x.setAttribute("aria-selected", x === button ? "true" : "false"); });
      qa(form, "[data-palette-panel]").forEach((panel) => { const active = panel.dataset.palettePanel === editMode; panel.hidden = !active; panel.classList.toggle("is-active", active); });
    }));

    const advancedButton = q(form, "[data-branding-advanced]");
    if (advancedButton) advancedButton.addEventListener("click", () => {
      advanced = !advanced;
      advancedButton.setAttribute("aria-expanded", advanced ? "true" : "false");
      advancedButton.textContent = advanced ? "Erweiterte Farben ausblenden" : "Erweiterte Farben";
      qa(form, "[data-advanced-colors]").forEach((node) => node.hidden = !advanced);
    });

    const autoButton = q(form, "[data-auto-contrast]");
    if (autoButton) autoButton.addEventListener("click", () => {
      ["light", "dark"].forEach((mode) => {
        const p = palette[mode];
        p.button_primary_text = contrastText(p.button_primary_bg);
        p.nav_active_text = contrastText(p.nav_active_bg);
        p.nav_text = contrastRatio(p.nav_bg, "#FFFFFF") > contrastRatio(p.nav_bg, "#0B1220") ? "#FFFFFF" : "#0B1220";
        p.button_secondary_text = contrastText(p.button_secondary_bg);
        p.heading = contrastText(p.surface_page);
        p.text = contrastText(p.surface_page);
      });
      syncFields();
    });

    qa(form, "[data-preview-mode-button]").forEach((button) => button.addEventListener("click", () => {
      const preview = q(form, "[data-branding-preview]");
      if (!preview) return;
      preview.dataset.previewMode = button.dataset.previewModeButton;
      qa(form, "[data-preview-mode-button]").forEach((x) => x.classList.toggle("is-active", x === button));
      syncPreview();
    }));

    const exportButton = q(form, "[data-branding-export]");
    if (exportButton) exportButton.addEventListener("click", () => {
      const profile = {schema: "netstyle-branding-v1", palette};
      const blob = new Blob([JSON.stringify(profile, null, 2)], {type: "application/json"});
      const url = URL.createObjectURL(blob);
      const link = document.createElement("a"); link.href = url; link.download = "netstyle-branding-profile.json"; link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    });
    const importButton = q(form, "[data-branding-import]");
    const importFile = q(form, "[data-branding-import-file]");
    if (importButton && importFile) {
      importButton.addEventListener("click", () => importFile.click());
      importFile.addEventListener("change", async () => {
        const file = importFile.files && importFile.files[0]; if (!file) return;
        try {
          const parsed = JSON.parse(await file.text());
          const incoming = parsed.palette || parsed;
          if (!incoming.light || !incoming.dark) throw new Error("Palette fehlt");
          ["light", "dark"].forEach((mode) => PALETTE_KEYS.forEach((key) => {
            if (!HEX.test(incoming[mode][key] || "")) throw new Error(`Ungültiger Farbwert ${mode}/${key}`);
          }));
          palette = clone(incoming);
          const individual = q(form, 'input[name="farbprofil"][value="individuell"]'); if (individual) individual.checked = true;
          syncFields();
        } catch (error) { window.alert(`Farbprofil konnte nicht importiert werden: ${error.message}`); }
      });
    }

    form.addEventListener("submit", () => {
      const selected = q(form, 'input[name="farbprofil"]:checked');
      if (selected && selected.value !== "individuell" && presets[selected.value]) {
        palette = clone(presets[selected.value]);
      }
      writeHidden();
    });
    syncFields();
  }

  function initWorktimeRows() {
    document.querySelectorAll("[data-worktime-form]").forEach((form) => {
      const refresh = () => {
        const selected = new Set(qa(form, 'input[name="arbeitstage"]:checked').map((el) => el.value));
        qa(form, "[data-worktime-day]").forEach((row) => {
          const enabled = selected.has(row.dataset.worktimeDay); row.classList.toggle("is-disabled", !enabled);
          qa(row, "input, select").forEach((field) => { field.disabled = !enabled; });
        });
      };
      qa(form, 'input[name="arbeitstage"]').forEach((box) => box.addEventListener("change", refresh)); refresh();
    });
    document.querySelectorAll("[data-user-worktime-table]").forEach((table) => {
      const form = table.closest("form"); if (!form) return;
      const standard = document.getElementById("id_arbeitstage_organisation_standard");
      const dayBoxes = qa(form, 'input[name="arbeitstage"]');
      const refresh = () => {
        const useStandard = Boolean(standard && standard.checked);
        const selected = new Set(dayBoxes.filter((el) => el.checked).map((el) => el.value));
        dayBoxes.forEach((box) => { box.disabled = useStandard; });
        qa(table, "[data-user-worktime-day]").forEach((row) => {
          const enabled = !useStandard && selected.has(row.dataset.userWorktimeDay); row.classList.toggle("is-disabled", !enabled);
          qa(row, "input, select").forEach((field) => { field.disabled = !enabled; });
        });
      };
      if (standard) standard.addEventListener("change", refresh);
      dayBoxes.forEach((box) => box.addEventListener("change", refresh)); refresh();
    });
  }

  document.addEventListener("DOMContentLoaded", () => {
    syncBrowserThemeColor();
    if (window.matchMedia) {
      const media = window.matchMedia("(prefers-color-scheme: dark)");
      if (media.addEventListener) media.addEventListener("change", syncBrowserThemeColor);
    }
    initUserMenu(); initPersonalThemePreview(); initLogoDropzones(); initBrandingEditor(); initWorktimeRows();
  });
})();
