#!/usr/bin/env python3
"""
Centralized Brand Engine for AVideo & Queue Movies Netflix-Grade Frontend
(Single Source of Truth: brand.json).

Reads brand.json at the repository root, extracts dominant primary and
high-contrast accent colors from brand/logo.png when configured as "AUTO",
auto-keys uniform opaque dark borders for crisp transparent navbar logos,
and generates:
  - view/img/brand/favicon.ico (+ root favicon.ico)
  - view/img/brand/apple-touch-icon.png (180x180)
  - view/img/brand/icon-192.png (192x192)
  - view/img/brand/icon-512.png (512x512)
  - view/img/brand/logo-navbar.png (retina 96px height, tightly cropped transparent PNG)
  - view/img/brand/logo-small.png (64x64 transparent emblem)
  - view/img/brand/logo-splash.png (512x512 splash logo)
  - manifest.json (PWA web app manifest)
  - view/css/brand-theme.css (Centralized :root tokens + 13 Netflix UI features + YouPHPFlix2 polish)
"""

from __future__ import annotations

import colorsys
import json
import math
import re
import sys
from pathlib import Path
from typing import Dict, List, Tuple

try:
    from PIL import Image, ImageDraw, ImageFilter
except ImportError as exc:
    sys.stderr.write("ERROR: Pillow is required. Install with `pip install pillow`.\n")
    raise SystemExit(1) from exc


DEFAULT_PRIMARY_HEX = "#E50914"
DEFAULT_ACCENT_HEX = "#38BDF8"
DEFAULT_BACKGROUND_HEX = "#0B0F17"


def normalize_hex(value: str, fallback: str) -> str:
    clean = str(value or "").strip()
    if re.fullmatch(r"#?[0-9A-Fa-f]{6}", clean):
        return f"#{clean.lstrip('#').upper()}"
    return fallback.upper()


def hex_to_rgb(hex_color: str) -> Tuple[int, int, int]:
    c = hex_color.lstrip("#")
    return int(c[0:2], 16), int(c[2:4], 16), int(c[4:6], 16)


def rgb_to_hex(rgb: Tuple[int, int, int]) -> str:
    r, g, b = (max(0, min(255, int(round(v)))) for v in rgb)
    return f"#{r:02X}{g:02X}{b:02X}"


def relative_luminance(rgb: Tuple[int, int, int]) -> float:
    def lin(ch: int) -> float:
        s = ch / 255.0
        return s / 12.92 if s <= 0.03928 else ((s + 0.055) / 1.055) ** 2.4

    r, g, b = rgb
    return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b)


def contrast_ratio(c1: Tuple[int, int, int], c2: Tuple[int, int, int]) -> float:
    l1 = relative_luminance(c1)
    l2 = relative_luminance(c2)
    hi, lo = (l1, l2) if l1 >= l2 else (l2, l1)
    return (hi + 0.05) / (lo + 0.05)


def ensure_high_contrast(
    rgb: Tuple[int, int, int], bg_rgb: Tuple[int, int, int], min_ratio: float = 4.8
) -> Tuple[int, int, int]:
    if contrast_ratio(rgb, bg_rgb) >= min_ratio:
        return rgb
    h, l, s = colorsys.rgb_to_hls(rgb[0] / 255.0, rgb[1] / 255.0, rgb[2] / 255.0)
    s = max(s, 0.78)
    for step in range(1, 32):
        cand_l = min(0.88, max(0.52, l + step * 0.025))
        r, g, b = colorsys.hls_to_rgb(h, cand_l, s)
        cand = (int(r * 255), int(g * 255), int(b * 255))
        if contrast_ratio(cand, bg_rgb) >= min_ratio:
            return cand
    return hex_to_rgb(DEFAULT_ACCENT_HEX)


def extract_colors_from_logo(logo: Image.Image, bg_hex: str) -> Tuple[str, str]:
    bg_rgb = hex_to_rgb(bg_hex)
    small = logo.convert("RGBA").resize((128, 128), Image.Resampling.LANCZOS)
    pixels = small.get_flattened_data() if hasattr(small, "get_flattened_data") else small.getdata()

    vibrant: List[Tuple[int, int, int]] = []
    for r, g, b, a in pixels:
        if a < 140:
            continue
        _, s, v = colorsys.rgb_to_hsv(r / 255.0, g / 255.0, b / 255.0)
        if s >= 0.24 and 0.16 <= v <= 0.98:
            vibrant.append((r, g, b))

    if len(vibrant) < 20:
        return DEFAULT_PRIMARY_HEX, DEFAULT_ACCENT_HEX

    strip = Image.new("RGB", (len(vibrant), 1))
    strip.putdata(vibrant)
    quantized = strip.quantize(colors=8, method=Image.Quantize.MEDIANCUT)
    palette = quantized.getpalette() or []
    counts = quantized.getcolors() or []
    counts.sort(key=lambda item: item[0], reverse=True)

    candidates: List[Tuple[int, Tuple[int, int, int], float]] = []
    for count, idx in counts:
        rgb = (palette[idx * 3], palette[idx * 3 + 1], palette[idx * 3 + 2])
        h, s, _ = colorsys.rgb_to_hsv(rgb[0] / 255.0, rgb[1] / 255.0, rgb[2] / 255.0)
        if s >= 0.20:
            candidates.append((count, rgb, h))

    if not candidates:
        return DEFAULT_PRIMARY_HEX, DEFAULT_ACCENT_HEX

    primary_rgb = ensure_high_contrast(candidates[0][1], bg_rgb, min_ratio=3.5)
    primary_h = candidates[0][2]

    accent_rgb: Tuple[int, int, int] | None = None
    for _, rgb, hue in candidates[1:]:
        hue_diff = min(abs(hue - primary_h), 1.0 - abs(hue - primary_h))
        if hue_diff >= 0.14:
            accent_rgb = ensure_high_contrast(rgb, bg_rgb, min_ratio=5.2)
            break

    if accent_rgb is None:
        comp_h = (primary_h + 0.52) % 1.0
        r, g, b = colorsys.hls_to_rgb(comp_h, 0.64, 0.86)
        accent_rgb = ensure_high_contrast(
            (int(r * 255), int(g * 255), int(b * 255)), bg_rgb, min_ratio=5.2
        )

    return rgb_to_hex(primary_rgb), rgb_to_hex(accent_rgb)


def key_uniform_opaque_background(logo: Image.Image) -> Image.Image:
    """If the logo has a uniform opaque corner background, key it to transparent with soft feathering."""
    rgba = logo.convert("RGBA")
    w, h = rgba.size
    corners = [
        rgba.getpixel((0, 0)),
        rgba.getpixel((w - 1, 0)),
        rgba.getpixel((0, h - 1)),
        rgba.getpixel((w - 1, h - 1)),
    ]
    if not all(c[3] >= 240 for c in corners):
        return rgba

    r0 = sum(c[0] for c in corners) / 4.0
    g0 = sum(c[1] for c in corners) / 4.0
    b0 = sum(c[2] for c in corners) / 4.0
    if any(math.sqrt((c[0] - r0) ** 2 + (c[1] - g0) ** 2 + (c[2] - b0) ** 2) > 28 for c in corners):
        return rgba

    src_pixels = rgba.get_flattened_data() if hasattr(rgba, "get_flattened_data") else rgba.getdata()
    new_pixels: List[Tuple[int, int, int, int]] = []
    for r, g, b, a in src_pixels:
        dist = math.sqrt((r - r0) ** 2 + (g - g0) ** 2 + (b - b0) ** 2)
        if dist <= 18.0:
            new_pixels.append((r, g, b, 0))
        elif dist <= 38.0:
            feather = int(round(a * ((dist - 18.0) / 20.0)))
            new_pixels.append((r, g, b, feather))
        else:
            new_pixels.append((r, g, b, a))

    out = Image.new("RGBA", (w, h))
    out.putdata(new_pixels)
    return out


def trim_logo(logo: Image.Image) -> Image.Image:
    keyed = key_uniform_opaque_background(logo)
    bbox = keyed.getbbox()
    return keyed.crop(bbox) if bbox else keyed


def fit_centered(
    trimmed: Image.Image, canvas_w: int, canvas_h: int, max_ratio: float = 0.80
) -> Image.Image:
    max_w = max(1, int(canvas_w * max_ratio))
    max_h = max(1, int(canvas_h * max_ratio))
    scale = min(max_w / trimmed.width, max_h / trimmed.height)
    new_w = max(1, int(round(trimmed.width * scale)))
    new_h = max(1, int(round(trimmed.height * scale)))
    resized = trimmed.resize((new_w, new_h), Image.Resampling.LANCZOS)
    canvas = Image.new("RGBA", (canvas_w, canvas_h), (0, 0, 0, 0))
    canvas.paste(resized, ((canvas_w - new_w) // 2, (canvas_h - new_h) // 2), resized)
    return canvas


def make_square_icon(trimmed: Image.Image, size: int, bg_hex: str, primary_hex: str) -> Image.Image:
    bg_rgb = hex_to_rgb(bg_hex)
    pr_rgb = hex_to_rgb(primary_hex)
    canvas = Image.new("RGBA", (size, size), (*bg_rgb, 255))
    glow = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    draw = ImageDraw.Draw(glow)
    margin = int(size * 0.14)
    draw.ellipse([margin, margin, size - margin, size - margin], fill=(*pr_rgb, 48))
    glow = glow.filter(ImageFilter.GaussianBlur(radius=max(3, size // 8)))
    composed = Image.alpha_composite(canvas, glow)
    fg = fit_centered(trimmed, size, size, max_ratio=0.78)
    return Image.alpha_composite(composed, fg).convert("RGBA")


def generate_css(
    app_name: str, primary_hex: str, accent_hex: str, bg_hex: str
) -> str:
    safe_name = app_name.replace("*/", "").replace("/*", "")
    return f"""/*
 * Auto-generated by scripts/apply_brand.py from brand.json
 * Brand: {safe_name}
 * Centralized Design Tokens + 13 Signature Netflix UI Features + YouPHPFlix2 Polish
 * GPU-composited animations only (transform, opacity); respects prefers-reduced-motion.
 */

:root,
.flickity-area {{
    --brand-bg: {bg_hex};
    --brand-surface: #141A26;
    --brand-surface-hover: #1D2536;
    --brand-primary: {primary_hex};
    --brand-accent: {accent_hex};
    --brand-text: #F5F7FA;
    --brand-muted: #9CA3AF;
    --brand-border: rgba(255, 255, 255, 0.10);
    --brand-font: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    --flix-surface: var(--brand-bg);
    --flix-text: var(--brand-text);
    color-scheme: dark;
}}

/* Zero white flash on load + crisp dark cinema typography */
html,
body {{
    background-color: var(--brand-bg);
    color: var(--brand-text);
    font-family: var(--brand-font);
    -webkit-font-smoothing: antialiased;
    text-rendering: optimizeLegibility;
}}

.nf-tabular {{
    font-variant-numeric: tabular-nums;
}}

/* Slim Dark Scrollbars */
::-webkit-scrollbar {{
    width: 8px;
    height: 8px;
}}

::-webkit-scrollbar-track {{
    background: var(--brand-bg);
}}

::-webkit-scrollbar-thumb {{
    background: #273248;
    border-radius: 999px;
}}

::-webkit-scrollbar-thumb:hover {{
    background: #3B4A68;
}}

/* Global Keyboard & TV Remote Accessibility (:focus-visible) */
.nf-app button:focus-visible,
.nf-app a:focus-visible,
.nf-app input:focus-visible,
.nf-app select:focus-visible,
.nf-app [tabindex]:focus-visible,
.nf-portal button:focus-visible,
.nf-modal button:focus-visible,
.nf-modal select:focus-visible,
.nf-modal [tabindex]:focus-visible,
.nf-player button:focus-visible,
.nf-player input:focus-visible,
.flix-carousel .thumbsImage:focus-visible {{
    outline: 3px solid var(--brand-accent) !important;
    outline-offset: 2px !important;
    transform: scale(1.04);
}}

body.nf-modal-open {{
    overflow: hidden !important;
}}

/* ==========================================================================
 * 2. TRANSPARENT-TO-SOLID STICKY TOP NAVBAR
 * ========================================================================== */
.nf-navbar {{
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    height: 68px;
    z-index: 900;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 4%;
    background: linear-gradient(180deg, rgba(11, 15, 23, 0.88) 0%, rgba(11, 15, 23, 0) 100%);
    transition: opacity 220ms ease;
}}

.nf-navbar::before {{
    content: "";
    position: absolute;
    inset: 0;
    background: rgba(11, 15, 23, 0.92);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border-bottom: 1px solid var(--brand-border);
    opacity: 0;
    transition: opacity 260ms ease;
    pointer-events: none;
    z-index: -1;
}}

.nf-navbar.is-scrolled::before {{
    opacity: 1;
}}

.nf-nav-left,
.nf-nav-right {{
    display: flex;
    align-items: center;
    gap: 18px;
}}

.nf-brand-link {{
    display: inline-flex;
    align-items: center;
    gap: 10px;
    text-decoration: none;
    color: var(--brand-text);
    font-weight: 800;
    font-size: 1.05rem;
    letter-spacing: -0.02em;
    flex-shrink: 0;
}}

.nf-brand-logo {{
    height: 36px;
    width: auto;
    max-width: 140px;
    object-fit: contain;
    display: block;
}}

.nf-nav-links {{
    display: flex;
    align-items: center;
    gap: 6px;
    list-style: none;
    margin: 0;
    padding: 0;
}}

.nf-nav-link {{
    background: transparent;
    border: 0;
    color: #D1D5DB;
    font-size: 0.9rem;
    font-weight: 600;
    padding: 7px 12px;
    border-radius: 6px;
    cursor: pointer;
    text-decoration: none;
    transition: color 160ms ease, transform 160ms ease;
}}

.nf-nav-link:hover,
.nf-nav-link.is-active {{
    color: var(--brand-text);
}}

.nf-nav-link.is-active {{
    position: relative;
}}

.nf-nav-link.is-active::after {{
    content: "";
    position: absolute;
    left: 12px;
    right: 12px;
    bottom: 1px;
    height: 2px;
    background: var(--brand-primary);
    border-radius: 2px;
}}

/* Expanding Search Box (GPU transform/opacity — no layout thrash) */
.nf-search-wrap {{
    position: relative;
    display: flex;
    align-items: center;
}}

.nf-search-box {{
    display: flex;
    align-items: center;
    background: rgba(20, 26, 38, 0.92);
    border: 1px solid var(--brand-border);
    border-radius: 999px;
    padding: 4px 10px;
    gap: 6px;
    transform-origin: right center;
    transform: scaleX(0.18);
    opacity: 0;
    pointer-events: none;
    transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1), opacity 180ms ease;
}}

.nf-search-wrap.is-open .nf-search-box {{
    transform: scaleX(1);
    opacity: 1;
    pointer-events: auto;
}}

.nf-search-input {{
    background: transparent;
    border: 0;
    color: var(--brand-text);
    font-size: 0.88rem;
    width: 210px;
    outline: none;
}}

.nf-search-input::placeholder {{
    color: var(--brand-muted);
}}

.nf-icon-btn {{
    width: 38px;
    height: 38px;
    border-radius: 999px;
    border: 1px solid var(--brand-border);
    background: rgba(20, 26, 38, 0.72);
    color: var(--brand-text);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: transform 160ms ease, background-color 160ms ease;
}}

.nf-icon-btn:hover {{
    background: var(--brand-surface-hover);
    transform: scale(1.06);
}}

.nf-dropdown-wrap {{
    position: relative;
}}

.nf-dropdown-menu {{
    position: absolute;
    top: calc(100% + 10px);
    right: 0;
    min-width: 210px;
    background: var(--brand-surface);
    border: 1px solid var(--brand-border);
    border-radius: 12px;
    padding: 8px;
    box-shadow: 0 20px 44px rgba(0, 0, 0, 0.7);
    opacity: 0;
    transform: translateY(-6px) scale(0.98);
    pointer-events: none;
    transition: opacity 160ms ease, transform 180ms ease;
    z-index: 950;
}}

.nf-dropdown-wrap.is-open .nf-dropdown-menu {{
    opacity: 1;
    transform: translateY(0) scale(1);
    pointer-events: auto;
}}

.nf-dropdown-item {{
    width: 100%;
    text-align: left;
    background: transparent;
    border: 0;
    color: var(--brand-text);
    padding: 9px 12px;
    border-radius: 8px;
    font-size: 0.86rem;
    font-weight: 500;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: space-between;
}}

.nf-dropdown-item:hover {{
    background: var(--brand-surface-hover);
}}

.nf-avatar-btn {{
    width: 36px;
    height: 36px;
    border-radius: 8px;
    border: 2px solid var(--brand-accent);
    background: linear-gradient(135deg, var(--brand-primary), #7F1D1D);
    color: #FFFFFF;
    font-weight: 800;
    font-size: 0.85rem;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: transform 160ms ease;
}}

.nf-avatar-btn:hover {{
    transform: scale(1.06);
}}

/* ==========================================================================
 * 1. FULL-BLEED HERO BILLBOARD (78vh desktop / 58vh mobile)
 * ========================================================================== */
.nf-hero {{
    position: relative;
    width: 100%;
    height: 78vh;
    min-height: 500px;
    max-height: 780px;
    overflow: hidden;
    background: var(--brand-bg);
    display: flex;
    align-items: flex-end;
}}

.nf-hero-media {{
    position: absolute;
    inset: 0;
    overflow: hidden;
}}

.nf-hero-poster,
.nf-hero-video {{
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
}}

.nf-hero-poster.is-kenburns {{
    animation: nf-kenburns 18s ease-in-out infinite alternate;
    will-change: transform;
}}

.nf-hero-video {{
    opacity: 0;
    transition: opacity 700ms ease;
    pointer-events: none;
}}

.nf-hero-video.is-visible {{
    opacity: 1;
}}

@keyframes nf-kenburns {{
    from {{ transform: scale(1.00) translate3d(0, 0, 0); }}
    to   {{ transform: scale(1.08) translate3d(-1.5%, -1%, 0); }}
}}

.nf-hero-scrim-left {{
    position: absolute;
    inset: 0;
    background: linear-gradient(90deg, rgba(11, 15, 23, 0.94) 0%, rgba(11, 15, 23, 0.62) 45%, rgba(11, 15, 23, 0.08) 100%);
    pointer-events: none;
}}

.nf-hero-scrim-bottom {{
    position: absolute;
    inset: 0;
    background: linear-gradient(0deg, var(--brand-bg) 0%, rgba(11, 15, 23, 0.55) 26%, transparent 60%);
    pointer-events: none;
}}

.nf-hero-content {{
    position: relative;
    z-index: 4;
    padding: 0 4% 72px;
    max-width: 680px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}}

.nf-hero-meta {{
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    font-size: 0.86rem;
    color: var(--brand-muted);
    font-weight: 600;
}}

.nf-hero-title {{
    margin: 0;
    font-size: clamp(2rem, 4.4vw, 3.6rem);
    font-weight: 900;
    line-height: 1.04;
    letter-spacing: -0.03em;
    color: var(--brand-text);
    text-shadow: 0 6px 24px rgba(0, 0, 0, 0.6);
}}

.nf-hero-synopsis {{
    margin: 0;
    font-size: 1rem;
    line-height: 1.5;
    color: #E5E7EB;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}}

.nf-hero-actions {{
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 6px;
}}

.nf-btn-play {{
    display: inline-flex;
    align-items: center;
    gap: 9px;
    padding: 12px 26px;
    border-radius: 8px;
    border: 0;
    background: var(--brand-text);
    color: #0B0F17;
    font-size: 1rem;
    font-weight: 800;
    cursor: pointer;
    transition: transform 160ms ease, opacity 160ms ease;
}}

.nf-btn-play:hover {{
    transform: scale(1.04);
    opacity: 0.94;
}}

.nf-btn-play--brand {{
    background: var(--brand-primary);
    color: #FFFFFF;
}}

.nf-btn-glass {{
    display: inline-flex;
    align-items: center;
    gap: 9px;
    padding: 12px 24px;
    border-radius: 8px;
    border: 1px solid rgba(255, 255, 255, 0.22);
    background: rgba(255, 255, 255, 0.14);
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
    color: var(--brand-text);
    font-size: 1rem;
    font-weight: 700;
    cursor: pointer;
    transition: transform 160ms ease, background-color 160ms ease;
}}

.nf-btn-glass:hover {{
    background: rgba(255, 255, 255, 0.22);
    transform: scale(1.04);
}}

.nf-hero-mute-wrap {{
    position: absolute;
    right: 4%;
    bottom: 76px;
    z-index: 5;
    display: flex;
    align-items: center;
    gap: 12px;
}}

.nf-hero-rating {{
    padding: 6px 14px 6px 12px;
    border-left: 3px solid var(--brand-accent);
    background: rgba(11, 15, 23, 0.72);
    font-size: 0.84rem;
    font-weight: 700;
    color: var(--brand-text);
}}

.nf-mute-pill {{
    width: 44px;
    height: 44px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    background: rgba(11, 15, 23, 0.58);
    color: var(--brand-text);
    font-size: 1.05rem;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: transform 160ms ease, background-color 160ms ease;
}}

.nf-mute-pill:hover {{
    transform: scale(1.08);
    background: rgba(20, 26, 38, 0.88);
}}

/* ==========================================================================
 * 4. SILK-SMOOTH HORIZONTAL CAROUSELS + PAGINATION DASHES
 * ========================================================================== */
.nf-main {{
    position: relative;
    z-index: 6;
    margin-top: -36px;
    padding-bottom: 72px;
    display: flex;
    flex-direction: column;
    gap: 34px;
}}

.nf-row-section {{
    position: relative;
    padding: 0 4%;
}}

.nf-row-header {{
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
    gap: 16px;
}}

.nf-row-title {{
    margin: 0;
    font-size: 1.22rem;
    font-weight: 800;
    letter-spacing: -0.015em;
    color: var(--brand-text);
    display: inline-flex;
    align-items: center;
    gap: 10px;
}}

.nf-row-dashes {{
    display: flex;
    align-items: center;
    gap: 4px;
    opacity: 0.45;
    transition: opacity 200ms ease;
}}

.nf-row-section:hover .nf-row-dashes {{
    opacity: 1;
}}

.nf-dash {{
    width: 14px;
    height: 3px;
    border-radius: 2px;
    background: rgba(255, 255, 255, 0.25);
    transition: background-color 200ms ease, transform 200ms ease;
}}

.nf-dash.is-active {{
    background: var(--brand-accent);
    transform: scaleX(1.25);
}}

.nf-carousel-shell {{
    position: relative;
}}

.nf-carousel-track {{
    display: flex;
    gap: 12px;
    overflow-x: auto;
    scroll-behavior: smooth;
    scrollbar-width: none;
    padding: 6px 2px 10px;
}}

.nf-carousel-track::-webkit-scrollbar {{
    display: none;
}}

.nf-chevron {{
    position: absolute;
    top: 6px;
    bottom: 10px;
    width: 48px;
    border: 0;
    background: linear-gradient(90deg, rgba(11, 15, 23, 0.92), transparent);
    color: var(--brand-text);
    font-size: 1.8rem;
    cursor: pointer;
    z-index: 12;
    opacity: 0;
    transition: opacity 200ms ease, transform 160ms ease;
    display: flex;
    align-items: center;
    justify-content: center;
}}

.nf-chevron--left {{
    left: -12px;
}}

.nf-chevron--right {{
    right: -12px;
    background: linear-gradient(270deg, rgba(11, 15, 23, 0.92), transparent);
}}

.nf-carousel-shell:hover .nf-chevron,
.nf-chevron:focus-visible {{
    opacity: 1;
}}

.nf-chevron:hover {{
    transform: scale(1.1);
}}

.nf-chevron[disabled] {{
    opacity: 0 !important;
    pointer-events: none;
}}

/* ==========================================================================
 * 10 & 11. CARDS, SMART CORNER BADGES & SKELETON SHIMMER (EXPLICIT ASPECT RATIO)
 * ========================================================================== */
.nf-card {{
    position: relative;
    flex: 0 0 248px;
    aspect-ratio: 16 / 9;
    border-radius: 10px;
    overflow: hidden;
    background: var(--brand-surface);
    border: 1px solid var(--brand-border);
    cursor: pointer;
    transition: transform 200ms cubic-bezier(0.22, 1, 0.36, 1);
}}

.nf-card--portrait {{
    flex: 0 0 176px;
    aspect-ratio: 2 / 3;
}}

.nf-card-img {{
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
    opacity: 0;
    transition: opacity 320ms ease;
}}

.nf-card-img.is-loaded {{
    opacity: 1;
}}

.nf-card-scrim {{
    position: absolute;
    inset: 0;
    background: linear-gradient(180deg, rgba(11, 15, 23, 0.35) 0%, transparent 40%, rgba(11, 15, 23, 0.92) 100%);
    pointer-events: none;
}}

.nf-card-badges-top {{
    position: absolute;
    top: 8px;
    left: 8px;
    right: 8px;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 6px;
    pointer-events: none;
    z-index: 3;
}}

.nf-badge-group {{
    display: flex;
    gap: 5px;
    flex-wrap: wrap;
}}

.nf-badge {{
    display: inline-flex;
    align-items: center;
    padding: 2px 7px;
    border-radius: 5px;
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #FFFFFF;
    background: rgba(11, 15, 23, 0.84);
    border: 1px solid rgba(255, 255, 255, 0.18);
}}

.nf-badge--new {{
    background: var(--brand-primary);
    border-color: transparent;
}}

.nf-badge--hd {{
    border-color: rgba(255, 255, 255, 0.45);
}}

.nf-badge--translator {{
    border-radius: 999px;
    text-transform: none;
    letter-spacing: 0.01em;
    border-color: var(--brand-accent);
    background: rgba(11, 15, 23, 0.88);
    color: #FFFFFF;
    max-width: 126px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}}

.nf-card-footer {{
    position: absolute;
    left: 10px;
    right: 10px;
    bottom: 10px;
    z-index: 3;
    pointer-events: none;
}}

.nf-card-title {{
    font-size: 0.88rem;
    font-weight: 700;
    color: var(--brand-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    text-shadow: 0 2px 8px rgba(0, 0, 0, 0.85);
}}

.nf-card-caption {{
    font-size: 0.72rem;
    color: #D1D5DB;
    margin-top: 2px;
    font-variant-numeric: tabular-nums;
}}

/* 6. Continue Watching Flush Bottom Progress Bar + Hover Dismiss */
.nf-cw-bar {{
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 4px;
    background: rgba(255, 255, 255, 0.22);
    z-index: 4;
}}

.nf-cw-fill {{
    height: 100%;
    background: var(--brand-primary);
    transform-origin: left center;
}}

.nf-cw-dismiss {{
    position: absolute;
    top: 8px;
    right: 8px;
    width: 26px;
    height: 26px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    background: rgba(11, 15, 23, 0.88);
    color: var(--brand-text);
    font-size: 0.95rem;
    line-height: 1;
    cursor: pointer;
    z-index: 6;
    opacity: 0;
    transition: opacity 160ms ease, transform 160ms ease;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}}

.nf-card:hover .nf-cw-dismiss,
.nf-cw-dismiss:focus-visible {{
    opacity: 1;
}}

/* 5. Top 10 Today Outlined Number Row */
.nf-top10-item {{
    position: relative;
    flex: 0 0 232px;
    display: flex;
    align-items: flex-end;
    padding-left: 62px;
}}

.nf-top10-rank {{
    position: absolute;
    left: -6px;
    bottom: -6px;
    width: 96px;
    height: 170px;
    pointer-events: none;
    user-select: none;
    z-index: 1;
}}

.nf-top10-item .nf-card {{
    position: relative;
    z-index: 2;
    flex: 0 0 170px;
    aspect-ratio: 2 / 3;
}}

/* 11. Skeleton Shimmer Placeholders */
.nf-skeleton {{
    position: relative;
    overflow: hidden;
    background: #141A26;
    border-radius: 10px;
}}

.nf-skeleton::after {{
    content: "";
    position: absolute;
    inset: 0;
    background: linear-gradient(90deg, transparent 0%, rgba(255, 255, 255, 0.08) 50%, transparent 100%);
    transform: translateX(-100%);
    animation: nf-shimmer 1.35s infinite;
}}

@keyframes nf-shimmer {{
    100% {{ transform: translateX(100%); }}
}}

/* ==========================================================================
 * 3. PORTAL-MOUNTED HOVER-TO-EXPAND PREVIEW CARD (DESKTOP ONLY)
 * ========================================================================== */
.nf-portal {{
    position: fixed;
    top: 0;
    left: 0;
    width: 336px;
    border-radius: 14px;
    overflow: hidden;
    background: var(--brand-surface);
    border: 1px solid rgba(255, 255, 255, 0.16);
    box-shadow: 0 28px 64px rgba(0, 0, 0, 0.85), 0 0 0 2px rgba(84, 210, 242, 0.32);
    z-index: 1200;
    opacity: 0;
    pointer-events: none;
    transform-origin: center center;
    transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1), opacity 180ms ease;
    will-change: transform, opacity;
}}

.nf-portal.is-visible {{
    opacity: 1;
    pointer-events: auto;
}}

.nf-portal-media {{
    position: relative;
    width: 100%;
    aspect-ratio: 16 / 9;
    background: #0B0F17;
    overflow: hidden;
}}

.nf-portal-poster,
.nf-portal-video {{
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
}}

.nf-portal-video {{
    opacity: 0;
    transition: opacity 320ms ease;
}}

.nf-portal-video.is-playing {{
    opacity: 1;
}}

.nf-portal-body {{
    padding: 14px 16px 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}}

.nf-portal-actions {{
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}}

.nf-portal-actions-left {{
    display: flex;
    align-items: center;
    gap: 8px;
}}

.nf-circle-btn {{
    width: 36px;
    height: 36px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.34);
    background: rgba(20, 26, 38, 0.88);
    color: var(--brand-text);
    font-size: 0.92rem;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: transform 160ms ease, background-color 160ms ease, border-color 160ms ease;
}}

.nf-circle-btn:hover {{
    transform: scale(1.1);
    border-color: var(--brand-accent);
}}

.nf-circle-btn--play {{
    background: var(--brand-text);
    color: #0B0F17;
    border-color: transparent;
}}

.nf-circle-btn.is-active {{
    background: var(--brand-primary);
    border-color: var(--brand-accent);
    color: #FFFFFF;
    animation: nf-pop 240ms cubic-bezier(0.22, 1, 0.36, 1);
}}

@keyframes nf-pop {{
    0%   {{ transform: scale(0.85); }}
    60%  {{ transform: scale(1.18); }}
    100% {{ transform: scale(1); }}
}}

.nf-portal-title {{
    margin: 0;
    font-size: 1rem;
    font-weight: 800;
    color: var(--brand-text);
}}

.nf-portal-meta {{
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    font-size: 0.78rem;
    color: var(--brand-muted);
    font-variant-numeric: tabular-nums;
}}

.nf-portal-genres {{
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    font-size: 0.76rem;
    color: #D1D5DB;
}}

/* ==========================================================================
 * 7. CINEMATIC "MORE INFO" MODAL (MAX-WIDTH 880px, ZERO PAGE RELOAD)
 * ========================================================================== */
.nf-modal-backdrop {{
    position: fixed;
    inset: 0;
    z-index: 1400;
    background: rgba(5, 8, 15, 0.80);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    overflow-y: auto;
    padding: 36px 16px;
    display: flex;
    justify-content: center;
    align-items: flex-start;
    opacity: 0;
    pointer-events: none;
    transition: opacity 220ms ease;
}}

.nf-modal-backdrop.is-open {{
    opacity: 1;
    pointer-events: auto;
}}

.nf-modal {{
    position: relative;
    width: 100%;
    max-width: 880px;
    border-radius: 16px;
    overflow: hidden;
    background: var(--brand-surface);
    border: 1px solid var(--brand-border);
    box-shadow: 0 32px 80px rgba(0, 0, 0, 0.85);
    transform: translateY(18px) scale(0.97);
    transition: transform 240ms cubic-bezier(0.22, 1, 0.36, 1);
}}

.nf-modal-backdrop.is-open .nf-modal {{
    transform: translateY(0) scale(1);
}}

.nf-modal-hero {{
    position: relative;
    width: 100%;
    aspect-ratio: 16 / 9;
    background: #0B0F17;
    overflow: hidden;
}}

.nf-modal-close {{
    position: absolute;
    top: 16px;
    right: 16px;
    z-index: 6;
    width: 40px;
    height: 40px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.25);
    background: rgba(11, 15, 23, 0.82);
    color: var(--brand-text);
    font-size: 1.3rem;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}}

.nf-modal-hero-overlay {{
    position: absolute;
    left: 28px;
    right: 28px;
    bottom: 24px;
    z-index: 4;
    display: flex;
    flex-direction: column;
    gap: 14px;
}}

.nf-modal-body {{
    padding: 24px 28px 32px;
    display: flex;
    flex-direction: column;
    gap: 28px;
}}

.nf-modal-grid {{
    display: grid;
    grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr);
    gap: 24px;
}}

.nf-modal-meta-col {{
    display: flex;
    flex-direction: column;
    gap: 10px;
    font-size: 0.86rem;
    color: #D1D5DB;
}}

.nf-meta-label {{
    color: var(--brand-muted);
    font-weight: 600;
}}

.nf-episodes-header {{
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 14px;
}}

.nf-season-select {{
    background: var(--brand-bg);
    color: var(--brand-text);
    border: 1px solid var(--brand-border);
    border-radius: 8px;
    padding: 8px 14px;
    font-size: 0.88rem;
    font-weight: 700;
    cursor: pointer;
}}

.nf-episode-list {{
    display: flex;
    flex-direction: column;
    gap: 10px;
}}

.nf-episode-row {{
    display: grid;
    grid-template-columns: 32px 156px minmax(0, 1fr);
    gap: 14px;
    align-items: center;
    padding: 12px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.03);
    border: 1px solid transparent;
    cursor: pointer;
    text-align: left;
    color: var(--brand-text);
    transition: background-color 160ms ease, border-color 160ms ease;
}}

.nf-episode-row:hover {{
    background: var(--brand-surface-hover);
    border-color: var(--brand-border);
}}

.nf-episode-thumb {{
    position: relative;
    width: 156px;
    aspect-ratio: 16 / 9;
    border-radius: 8px;
    overflow: hidden;
    background: #0B0F17;
}}

.nf-episode-thumb img {{
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}}

.nf-more-grid {{
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}}

.nf-more-card {{
    background: #0F1521;
    border: 1px solid var(--brand-border);
    border-radius: 10px;
    overflow: hidden;
    cursor: pointer;
    text-align: left;
    padding: 0;
    color: var(--brand-text);
    transition: transform 180ms ease;
}}

.nf-more-card:hover {{
    transform: scale(1.03);
}}

.nf-more-thumb {{
    position: relative;
    width: 100%;
    aspect-ratio: 16 / 9;
    overflow: hidden;
}}

.nf-more-thumb img {{
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}}

.nf-more-info {{
    padding: 10px 12px 12px;
    display: flex;
    flex-direction: column;
    gap: 6px;
}}

/* ==========================================================================
 * 8. FULL-SCREEN INSTANT LIVE SEARCH OVERLAY + FILTER CHIPS
 * ========================================================================== */
.nf-search-overlay {{
    position: fixed;
    inset: 68px 0 0 0;
    z-index: 880;
    background: rgba(11, 15, 23, 0.97);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    overflow-y: auto;
    padding: 28px 4% 64px;
    opacity: 0;
    pointer-events: none;
    transition: opacity 200ms ease;
}}

.nf-search-overlay.is-open {{
    opacity: 1;
    pointer-events: auto;
}}

.nf-filter-chips {{
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin: 14px 0 24px;
}}

.nf-chip {{
    padding: 7px 16px;
    border-radius: 999px;
    border: 1px solid var(--brand-border);
    background: var(--brand-surface);
    color: #D1D5DB;
    font-size: 0.85rem;
    font-weight: 700;
    cursor: pointer;
    transition: transform 160ms ease, background-color 160ms ease, border-color 160ms ease;
}}

.nf-chip:hover {{
    transform: scale(1.04);
    background: var(--brand-surface-hover);
}}

.nf-chip.is-active {{
    background: var(--brand-primary);
    border-color: var(--brand-accent);
    color: #FFFFFF;
}}

.nf-search-grid {{
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
    gap: 16px;
}}

.nf-search-grid .nf-card {{
    flex: none;
    width: 100%;
}}

/* ==========================================================================
 * 9. CLEAN CINEMA VIDEO PLAYER OVERLAYS (view/js/netflix-player.js)
 * ========================================================================== */
.nf-player-overlay {{
    position: fixed;
    inset: 0;
    z-index: 1600;
    background: #000000;
    display: flex;
    align-items: center;
    justify-content: center;
    opacity: 0;
    pointer-events: none;
    transition: opacity 220ms ease;
}}

.nf-player-overlay.is-open {{
    opacity: 1;
    pointer-events: auto;
}}

.nf-player {{
    position: relative;
    width: 100%;
    height: 100%;
    background: #000000;
    overflow: hidden;
    user-select: none;
}}

.nf-player-video,
.nf-player-canvas {{
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: contain;
    background: #000000;
}}

.nf-player-topbar,
.nf-player-controls {{
    position: absolute;
    left: 0;
    right: 0;
    z-index: 10;
    transition: opacity 240ms ease;
}}

.nf-player-topbar {{
    top: 0;
    padding: 20px 28px;
    background: linear-gradient(180deg, rgba(0, 0, 0, 0.85) 0%, transparent 100%);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
}}

.nf-player-controls {{
    bottom: 0;
    padding: 18px 28px 24px;
    background: linear-gradient(0deg, rgba(0, 0, 0, 0.92) 0%, transparent 100%);
    display: flex;
    flex-direction: column;
    gap: 12px;
}}

.nf-player.is-idle .nf-player-topbar,
.nf-player.is-idle .nf-player-controls {{
    opacity: 0;
    pointer-events: none;
}}

.nf-player-ripple {{
    position: absolute;
    left: 50%;
    top: 50%;
    transform: translate(-50%, -50%) scale(0.8);
    width: 84px;
    height: 84px;
    border-radius: 999px;
    background: rgba(11, 15, 23, 0.78);
    border: 2px solid var(--brand-accent);
    color: #FFFFFF;
    font-size: 1.7rem;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
    opacity: 0;
    pointer-events: none;
    z-index: 12;
}}

.nf-player-ripple.is-burst {{
    animation: nf-ripple-burst 520ms cubic-bezier(0.22, 1, 0.36, 1) forwards;
}}

@keyframes nf-ripple-burst {{
    0%   {{ opacity: 0.95; transform: translate(-50%, -50%) scale(0.8); }}
    60%  {{ opacity: 0.95; transform: translate(-50%, -50%) scale(1.12); }}
    100% {{ opacity: 0; transform: translate(-50%, -50%) scale(1.3); }}
}}

.nf-scrubber-wrap {{
    position: relative;
    display: flex;
    align-items: center;
    gap: 12px;
}}

.nf-scrubber-tooltip {{
    position: absolute;
    bottom: 26px;
    padding: 4px 10px;
    border-radius: 6px;
    background: var(--brand-surface);
    border: 1px solid var(--brand-accent);
    color: var(--brand-text);
    font-size: 0.78rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    opacity: 0;
    pointer-events: none;
    transform: translateX(-50%);
    transition: opacity 120ms ease;
}}

.nf-scrubber-tooltip.is-visible {{
    opacity: 1;
}}

.nf-scrubber {{
    flex: 1;
    accent-color: var(--brand-primary);
    cursor: pointer;
}}

.nf-controls-row {{
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}}

.nf-controls-group {{
    display: flex;
    align-items: center;
    gap: 10px;
}}

.nf-skip-intro {{
    position: absolute;
    right: 28px;
    bottom: 118px;
    z-index: 14;
    padding: 10px 20px;
    border-radius: 8px;
    border: 1px solid rgba(255, 255, 255, 0.72);
    background: rgba(11, 15, 23, 0.86);
    color: #FFFFFF;
    font-size: 0.92rem;
    font-weight: 800;
    cursor: pointer;
    opacity: 0;
    transform: translateY(10px);
    pointer-events: none;
    transition: opacity 220ms ease, transform 220ms ease;
}}

.nf-skip-intro.is-visible {{
    opacity: 1;
    transform: translateY(0);
    pointer-events: auto;
}}

.nf-next-ep {{
    position: absolute;
    right: 28px;
    bottom: 118px;
    z-index: 15;
    width: 340px;
    border-radius: 14px;
    background: rgba(20, 26, 38, 0.95);
    border: 1px solid var(--brand-accent);
    padding: 14px;
    box-shadow: 0 24px 56px rgba(0, 0, 0, 0.85);
    display: flex;
    flex-direction: column;
    gap: 12px;
    opacity: 0;
    transform: translateY(14px);
    pointer-events: none;
    transition: opacity 240ms ease, transform 240ms ease;
}}

.nf-next-ep.is-visible {{
    opacity: 1;
    transform: translateY(0);
    pointer-events: auto;
}}

.nf-next-ep-head {{
    display: flex;
    align-items: center;
    gap: 12px;
}}

.nf-next-ep-thumb {{
    width: 112px;
    aspect-ratio: 16 / 9;
    border-radius: 8px;
    object-fit: cover;
    flex-shrink: 0;
}}

.nf-subtitle-line {{
    position: absolute;
    left: 50%;
    bottom: 108px;
    transform: translateX(-50%);
    max-width: 78%;
    padding: 6px 14px;
    border-radius: 6px;
    background: rgba(0, 0, 0, 0.72);
    color: #FFFFFF;
    font-weight: 600;
    text-align: center;
    pointer-events: none;
    z-index: 9;
}}

.nf-track-popover {{
    position: absolute;
    right: 28px;
    bottom: 84px;
    z-index: 16;
    width: 320px;
    border-radius: 12px;
    background: var(--brand-surface);
    border: 1px solid var(--brand-border);
    padding: 14px;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8);
    display: none;
    flex-direction: column;
    gap: 12px;
}}

.nf-track-popover.is-open {{
    display: flex;
}}

/* 12. Bottom-Center Dark Toast */
.nf-toast {{
    position: fixed;
    left: 50%;
    bottom: 28px;
    z-index: 2000;
    transform: translate(-50%, 16px);
    opacity: 0;
    pointer-events: none;
    padding: 11px 20px;
    border-radius: 999px;
    background: var(--brand-surface);
    border: 1px solid var(--brand-accent);
    color: var(--brand-text);
    font-size: 0.9rem;
    font-weight: 700;
    box-shadow: 0 16px 40px rgba(0, 0, 0, 0.72);
    transition: opacity 200ms ease, transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
}}

.nf-toast.is-visible {{
    opacity: 1;
    transform: translate(-50%, 0);
}}

/* ==========================================================================
 * AVIDEO YouPHPFlix2 SCOPED INTEGRATION (Zero Core File Edits)
 * ========================================================================== */
#mainNavBar,
.navbar-fixed-top,
.navbar-default {{
    background: linear-gradient(180deg, rgba(11, 15, 23, 0.96) 0%, rgba(11, 15, 23, 0.86) 100%) !important;
    border-bottom: 1px solid var(--brand-border) !important;
    backdrop-filter: blur(12px);
}}

#mainNavBar #mainNavbarLogo img,
#mainNavBar .navbar-brand img,
.navbar-brand img {{
    max-height: 44px !important;
    height: auto !important;
    width: auto !important;
    max-width: 100%;
    object-fit: contain;
}}

#mainContainer.flickity-area,
.flix-catalog {{
    background-color: var(--brand-bg) !important;
    color: var(--brand-text) !important;
}}

.flix-hero,
#bigVideo {{
    background-color: var(--brand-surface);
    border-radius: 14px;
    overflow: hidden;
    position: relative;
}}

.flix-carousel .thumbsImage,
.galleryVideo .thumbsImage {{
    position: relative;
    border-radius: 10px !important;
    background-color: var(--brand-surface);
    transition: transform 200ms cubic-bezier(0.22, 1, 0.36, 1);
    border: 2px solid transparent;
}}

.flix-carousel .progress,
.thumbsImage .progress,
.progressVideo {{
    background-color: rgba(255, 255, 255, 0.22) !important;
    height: 4px !important;
    border-radius: 999px !important;
    overflow: hidden;
}}

.flix-carousel .progress-bar,
.thumbsImage .progress-bar,
.progressVideo .progress-bar {{
    background: var(--brand-primary) !important;
}}

.custom-platform-translator-badge {{
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    color: #FFFFFF !important;
    background: rgba(11, 15, 23, 0.88);
    border: 1px solid var(--brand-accent);
}}

.custom-platform-translator-badge--card {{
    position: absolute;
    top: 8px;
    right: 8px;
    z-index: 15;
    pointer-events: none;
}}

.custom-platform-translator-badge--watch {{
    background: var(--brand-primary);
    font-size: 13px;
    padding: 5px 14px;
    margin: 6px 0;
}}

/* ==========================================================================
 * LIVE AVIDEO HOMEPAGE NETFLIX MODE (ZERO CORE FILE EDITS)
 * ========================================================================== */
html.qm-netflix-home-init body > *:not(#nf-live-root):not(.nf-portal):not(.nf-modal-backdrop):not(.nf-player-overlay):not(.nf-toast),
body.qm-netflix-home > *:not(#nf-live-root):not(.nf-portal):not(.nf-modal-backdrop):not(.nf-player-overlay):not(.nf-toast) {{
    display: none !important;
}}

body.qm-netflix-home {{
    margin: 0 !important;
    padding: 0 !important;
    background: var(--brand-bg) !important;
    overflow-x: hidden;
}}

/* Hide ugly raw AVideo empty-state boxes cleanly across category/list pages */
.alert-warning img[src*="videoNotFound"],
.videoNotFound,
#videoNotFound {{
    display: none !important;
}}

.nf-admin-pill {{
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 13px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.18);
    color: var(--brand-text);
    font-size: 0.78rem;
    font-weight: 700;
    letter-spacing: 0.02em;
    text-decoration: none;
    transition: transform 160ms ease, background-color 160ms ease, border-color 160ms ease;
}}

.nf-admin-pill:hover,
.nf-admin-pill:focus-visible {{
    background: rgba(228, 52, 37, 0.24);
    border-color: var(--brand-accent);
    color: #FFFFFF;
    text-decoration: none;
    transform: scale(1.04);
}}

.nf-hero--empty {{
    background: radial-gradient(circle at 72% 30%, rgba(228, 52, 37, 0.24), transparent 55%),
        radial-gradient(circle at 22% 72%, rgba(84, 210, 242, 0.16), transparent 50%),
        var(--brand-bg);
}}

/* ==========================================================================
 * RESPONSIVE & ACCESSIBILITY (PREFERS-REDUCED-MOTION)
 * ========================================================================== */
@media (max-width: 900px) {{
    .nf-hero {{
        height: 58vh;
        min-height: 380px;
    }}
    .nf-nav-links {{
        display: none;
    }}
    .nf-modal-grid {{
        grid-template-columns: 1fr;
    }}
    .nf-more-grid {{
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }}
    .nf-card {{
        flex: 0 0 210px;
    }}
    .nf-episode-row {{
        grid-template-columns: 24px 116px minmax(0, 1fr);
    }}
    .nf-episode-thumb {{
        width: 116px;
    }}
}}

@media (prefers-reduced-motion: reduce) {{
    *,
    *::before,
    *::after {{
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
        transition-duration: 0.01ms !important;
        scroll-behavior: auto !important;
    }}
    .nf-hero-poster.is-kenburns {{
        animation: none !important;
    }}
    .nf-skeleton::after {{
        animation: none !important;
    }}
}}

/* ==========================================================================
 * UI POLISH (preserved across brand regeneration)
 * ========================================================================== */
.nf-app,
.nf-app *,
.nf-portal,
.nf-portal *,
.nf-modal,
.nf-modal *,
.nf-player,
.nf-player * {{
    font-family: var(--brand-font);
}}

.nf-app button,
.nf-app input,
.nf-app select {{
    font-family: inherit;
}}

.nf-brand-logo {{
    height: 46px;
    max-width: 190px;
    filter: drop-shadow(0 2px 8px rgba(0, 0, 0, 0.55));
}}

.nf-brand-link {{
    font-size: 1.15rem;
}}

.nf-nav-link {{
    font-size: 0.95rem;
}}

.nf-hero-content {{
    max-width: 720px;
    padding-bottom: 84px;
}}

.nf-hero-title {{
    font-size: clamp(2.2rem, 5vw, 4rem);
    letter-spacing: -0.025em;
    text-transform: none;
}}

.nf-hero-synopsis {{
    font-size: 1.08rem;
    line-height: 1.55;
    max-width: 62ch;
    -webkit-line-clamp: 3;
    text-shadow: 0 2px 12px rgba(0, 0, 0, 0.7);
}}

.nf-hero-meta {{
    font-size: 0.92rem;
}}

.nf-btn-play,
.nf-btn-glass {{
    padding: 13px 28px;
    border-radius: 10px;
}}

.nf-row-title {{
    font-size: 1.3rem;
    letter-spacing: -0.01em;
}}

@media (max-width: 600px) {{
    .nf-navbar {{
        height: 60px;
    }}
    .nf-brand-logo {{
        height: 38px;
        max-width: 150px;
    }}
    .nf-hero {{
        min-height: 470px;
    }}
    .nf-hero-content {{
        padding-bottom: 52px;
    }}
    .nf-hero-synopsis {{
        font-size: 0.98rem;
        -webkit-line-clamp: 3;
    }}
    .nf-hero-mute-wrap {{
        bottom: auto;
        top: 76px;
        right: 4%;
        gap: 8px;
    }}
    .nf-hero-actions {{
        flex-wrap: wrap;
        gap: 10px;
    }}
    .nf-btn-play,
    .nf-btn-glass {{
        padding: 10px 18px;
        font-size: 0.95rem;
    }}
}}

/* ==========================================================================
 * PHONE BOTTOM BAR, FOOTER, PHONE SEARCH FIX
 * ========================================================================== */
.nf-bottom-bar {{
    display: none;
}}

.nf-footer {{
    position: relative;
    z-index: 6;
    margin-top: 24px;
    padding: 36px 4% 40px;
    border-top: 1px solid var(--brand-border);
    background: linear-gradient(180deg, rgba(11, 15, 23, 0) 0%, rgba(8, 11, 18, 0.9) 100%);
    color: var(--brand-muted);
}}

.nf-footer-top {{
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 24px;
}}

.nf-footer-brand strong {{
    color: var(--brand-text);
    font-size: 1.15rem;
    letter-spacing: -0.01em;
}}

.nf-footer-brand p {{
    margin: 6px 0 0;
    font-size: 0.9rem;
}}

.nf-footer-links {{
    display: flex;
    flex-wrap: wrap;
    gap: 6px 22px;
}}

.nf-footer-link {{
    background: transparent;
    border: 0;
    padding: 4px 0;
    color: #D1D5DB;
    font-size: 0.92rem;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    transition: color 160ms ease;
}}

.nf-footer-link:hover {{
    color: var(--brand-text);
}}

.nf-footer-copy {{
    margin: 28px 0 0;
    font-size: 0.8rem;
}}

@media (max-width: 768px) {{
    .nf-search-wrap > .nf-icon-btn {{
        display: none;
    }}
    .nf-search-box {{
        position: fixed;
        top: 8px;
        left: 12px;
        right: 12px;
        z-index: 5;
        padding: 8px 12px;
        background: rgba(20, 26, 38, 0.98);
        transform-origin: center top;
        transform: scaleY(0.6);
    }}
    .nf-search-wrap.is-open .nf-search-box {{
        transform: scaleY(1);
    }}
    .nf-search-input {{
        flex: 1;
        width: 100%;
        font-size: 1rem;
    }}
    .nf-search-input:focus-visible {{
        outline: none !important;
        transform: none;
    }}
    .nf-search-overlay {{
        inset: 60px 0 68px 0;
    }}

    .nf-bottom-bar {{
        position: fixed;
        left: 0;
        right: 0;
        bottom: 0;
        z-index: 890;
        display: flex;
        justify-content: space-around;
        padding: 6px 4px calc(6px + env(safe-area-inset-bottom, 0px));
        background: rgba(11, 15, 23, 0.96);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        border-top: 1px solid var(--brand-border);
    }}
    .nf-bottom-item {{
        flex: 1;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 3px;
        padding: 6px 0;
        background: transparent;
        border: 0;
        color: var(--brand-muted);
        font-size: 0.7rem;
        font-weight: 600;
        cursor: pointer;
        -webkit-tap-highlight-color: transparent;
    }}
    .nf-bottom-item svg {{
        width: 22px;
        height: 22px;
    }}
    .nf-bottom-item.is-active {{
        color: var(--brand-text);
    }}
    .nf-bottom-item.is-active svg {{
        stroke: var(--brand-primary);
    }}
    .nf-footer {{
        padding-bottom: 96px;
    }}
    .nf-toast {{
        bottom: 84px;
    }}
}}

/* ==========================================================================
 * FREE / PREMIUM TIER PILLS, OFFLINE VAULT DOWNLOADS & DEVICE LIMIT MODAL
 * ========================================================================== */
.nf-badge--free {{
    background: linear-gradient(135deg, #059669, #10B981);
    border-color: rgba(167, 243, 208, 0.45);
    color: #FFFFFF;
}}

.nf-badge--premium {{
    background: linear-gradient(135deg, var(--brand-primary), #D97706);
    border-color: rgba(253, 230, 138, 0.45);
    color: #FFFFFF;
}}

.nf-offline-btn,
.nf-offline-cancel {{
    padding: 10px 18px;
    font-size: 0.88rem;
}}

.nf-offline-progress {{
    width: 100%;
    max-width: 360px;
    height: 6px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.16);
    overflow: hidden;
}}

.nf-offline-progress-fill {{
    height: 100%;
    width: 0%;
    background: linear-gradient(90deg, var(--brand-primary), var(--brand-accent));
    transition: width 180ms ease;
}}

.nf-player-offline-btn {{
    padding: 7px 14px;
    font-size: 0.82rem;
}}

.nf-downloads-section {{
    padding-top: 20px;
}}

.nf-downloads-note {{
    margin: -4px 0 20px;
    color: var(--brand-muted);
    font-size: 0.9rem;
}}

.nf-downloads-grid {{
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(290px, 1fr));
    gap: 18px;
}}

.nf-downloads-card {{
    background: var(--brand-surface);
    border: 1px solid var(--brand-border);
    border-radius: 14px;
    overflow: hidden;
    display: flex;
    flex-direction: column;
}}

.nf-downloads-thumb {{
    width: 100%;
    aspect-ratio: 16 / 9;
    background: #0B0F17;
    overflow: hidden;
}}

.nf-downloads-thumb img {{
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}}

.nf-downloads-body {{
    padding: 14px 16px 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}}

.nf-downloads-title {{
    margin: 0;
    font-size: 1rem;
    font-weight: 800;
    color: var(--brand-text);
}}

.nf-downloads-meta {{
    font-size: 0.8rem;
    color: var(--brand-muted);
}}

.nf-downloads-actions {{
    display: flex;
    align-items: center;
    gap: 10px;
    margin-top: 4px;
}}

.nf-player-notice-backdrop {{
    position: absolute;
    inset: 0;
    z-index: 30;
    background: rgba(5, 8, 15, 0.86);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    opacity: 0;
    pointer-events: none;
    transition: opacity 200ms ease;
}}

.nf-player-notice-backdrop.is-open {{
    opacity: 1;
    pointer-events: auto;
}}

.nf-player-notice-card {{
    width: 100%;
    max-width: 520px;
    background: var(--brand-surface);
    border: 1px solid var(--brand-border);
    border-radius: 16px;
    padding: 26px;
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.8);
    display: flex;
    flex-direction: column;
    gap: 14px;
}}

.nf-player-notice-title {{
    margin: 0;
    font-size: 1.35rem;
    font-weight: 900;
    color: var(--brand-text);
}}

.nf-player-notice-msg {{
    margin: 0;
    color: #D1D5DB;
    line-height: 1.55;
    font-size: 0.94rem;
}}

.nf-player-notice-devices {{
    margin: 0;
    padding: 10px 14px 10px 28px;
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid var(--brand-border);
    border-radius: 10px;
    color: #E5E7EB;
    font-size: 0.86rem;
}}

.nf-player-notice-actions {{
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 4px;
}}

.nf-player-notice-actions a {{
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}}
"""


def main() -> int:
    repo_root = Path(__file__).resolve().parent.parent
    brand_json_path = repo_root / "brand.json"
    if not brand_json_path.exists():
        sys.stderr.write(f"ERROR: Missing {brand_json_path}\n")
        return 1

    brand: Dict[str, object] = json.loads(brand_json_path.read_text(encoding="utf-8"))
    app_name = str(brand.get("app_name", "Queue Movies")).strip() or "Queue Movies"
    domain = str(brand.get("domain", "stream.yourdomain.com")).strip()
    logo_rel = str(brand.get("logo_source_path", "brand/logo.png")).strip()
    bg_hex = normalize_hex(str(brand.get("background_hex", DEFAULT_BACKGROUND_HEX)), DEFAULT_BACKGROUND_HEX)
    primary_cfg = str(brand.get("primary_hex", "AUTO")).strip().upper()
    accent_cfg = str(brand.get("accent_hex", "AUTO")).strip().upper()

    logo_path = (repo_root / logo_rel).resolve()
    if not logo_path.is_relative_to(repo_root) or not logo_path.exists():
        sys.stderr.write(f"ERROR: Invalid or missing logo file: {logo_rel}\n")
        return 1

    raw_logo = Image.open(logo_path).convert("RGBA")
    auto_primary, auto_accent = extract_colors_from_logo(raw_logo, bg_hex)
    primary_hex = auto_primary if primary_cfg == "AUTO" else normalize_hex(primary_cfg, auto_primary)
    accent_hex = auto_accent if accent_cfg == "AUTO" else normalize_hex(accent_cfg, auto_accent)

    trimmed = trim_logo(raw_logo)

    brand_img_dir = repo_root / "view" / "img" / "brand"
    brand_img_dir.mkdir(parents=True, exist_ok=True)

    icon_512 = make_square_icon(trimmed, 512, bg_hex, primary_hex)
    icon_192 = make_square_icon(trimmed, 192, bg_hex, primary_hex)
    apple_icon = make_square_icon(trimmed, 180, bg_hex, primary_hex)
    favicon_src = make_square_icon(trimmed, 64, bg_hex, primary_hex)

    icon_512.save(brand_img_dir / "icon-512.png", "PNG")
    icon_192.save(brand_img_dir / "icon-192.png", "PNG")
    apple_icon.save(brand_img_dir / "apple-touch-icon.png", "PNG")
    favicon_src.save(
        brand_img_dir / "favicon.ico",
        format="ICO",
        sizes=[(16, 16), (32, 32), (48, 48), (64, 64)],
    )
    favicon_src.save(
        repo_root / "favicon.ico",
        format="ICO",
        sizes=[(16, 16), (32, 32), (48, 48)],
    )

    nav_h = 96
    nav_w = max(1, int(round(trimmed.width * (nav_h / trimmed.height))))
    trimmed.resize((nav_w, nav_h), Image.Resampling.LANCZOS).save(
        brand_img_dir / "logo-navbar.png", "PNG"
    )
    fit_centered(trimmed, 64, 64, max_ratio=0.90).save(
        brand_img_dir / "logo-small.png", "PNG"
    )
    fit_centered(trimmed, 512, 512, max_ratio=0.86).save(
        brand_img_dir / "logo-splash.png", "PNG"
    )

    short_name = app_name[:12].strip() if len(app_name) > 12 else app_name
    manifest = {
        "name": app_name,
        "short_name": short_name,
        "description": f"{app_name} — Cinema & Streaming Platform",
        "start_url": "/",
        "display": "standalone",
        "orientation": "any",
        "background_color": bg_hex,
        "theme_color": primary_hex,
        "icons": [
            {
                "src": "/view/img/brand/icon-192.png",
                "sizes": "192x192",
                "type": "image/png",
                "purpose": "any maskable",
            },
            {
                "src": "/view/img/brand/icon-512.png",
                "sizes": "512x512",
                "type": "image/png",
                "purpose": "any maskable",
            },
        ],
    }
    (repo_root / "manifest.json").write_text(
        json.dumps(manifest, indent=2) + "\n", encoding="utf-8"
    )

    css_path = repo_root / "view" / "css" / "brand-theme.css"
    css_path.parent.mkdir(parents=True, exist_ok=True)
    css_path.write_text(
        generate_css(app_name, primary_hex, accent_hex, bg_hex), encoding="utf-8"
    )

    resolved = {
        "app_name": app_name,
        "domain": domain,
        "primary_hex": primary_hex,
        "accent_hex": accent_hex,
        "background_hex": bg_hex,
    }
    (brand_img_dir / "brand-tokens.json").write_text(
        json.dumps(resolved, indent=2) + "\n", encoding="utf-8"
    )

    print(f"[brand] App Name      : {app_name}")
    print(f"[brand] Domain        : {domain}")
    print(f"[brand] Logo Source   : {logo_path} (trimmed={trimmed.width}x{trimmed.height})")
    print(f"[brand] Background    : {bg_hex}")
    print(f"[brand] Primary Color : {primary_hex} (config={primary_cfg})")
    print(f"[brand] Accent Color  : {accent_hex} (config={accent_cfg})")
    print("[brand] Generated PWA icons, retina logos, manifest.json, and full Netflix view/css/brand-theme.css.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
