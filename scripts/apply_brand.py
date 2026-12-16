#!/usr/bin/env python3
"""
Centralized Brand Engine for AVideo (Single Source of Truth: brand.json).

Reads brand.json at the repository root, extracts dominant primary and
high-contrast accent colors from brand/logo.png when configured as "AUTO"
(defaulting to #E50914 and #0B0F17 dark cinema aesthetics), and generates:
  - view/img/brand/favicon.ico (+ root favicon.ico)
  - view/img/brand/apple-touch-icon.png (180x180)
  - view/img/brand/icon-192.png (192x192)
  - view/img/brand/icon-512.png (512x512)
  - view/img/brand/logo-navbar.png (height 64px, crisp navbar logo)
  - view/img/brand/logo-splash.png (512x512 splash logo)
  - manifest.json (PWA web app manifest)
  - view/css/brand-theme.css (YouPHPFlix2 dark cinema theme, 1.05x hover zoom,
    accent focus rings, branded navbar logo, Continue Watching progress bars)
"""

from __future__ import annotations

import colorsys
import json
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


def trim_and_fit(
    logo: Image.Image, canvas_w: int, canvas_h: int, max_ratio: float = 0.80
) -> Image.Image:
    rgba = logo.convert("RGBA")
    bbox = rgba.getbbox()
    if bbox:
        rgba = rgba.crop(bbox)
    max_w = max(1, int(canvas_w * max_ratio))
    max_h = max(1, int(canvas_h * max_ratio))
    scale = min(max_w / rgba.width, max_h / rgba.height)
    new_w = max(1, int(round(rgba.width * scale)))
    new_h = max(1, int(round(rgba.height * scale)))
    resized = rgba.resize((new_w, new_h), Image.Resampling.LANCZOS)
    canvas = Image.new("RGBA", (canvas_w, canvas_h), (0, 0, 0, 0))
    canvas.paste(resized, ((canvas_w - new_w) // 2, (canvas_h - new_h) // 2), resized)
    return canvas


def make_square_icon(logo: Image.Image, size: int, bg_hex: str, primary_hex: str) -> Image.Image:
    bg_rgb = hex_to_rgb(bg_hex)
    pr_rgb = hex_to_rgb(primary_hex)
    canvas = Image.new("RGBA", (size, size), (*bg_rgb, 255))
    glow = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    draw = ImageDraw.Draw(glow)
    margin = int(size * 0.14)
    draw.ellipse([margin, margin, size - margin, size - margin], fill=(*pr_rgb, 48))
    glow = glow.filter(ImageFilter.GaussianBlur(radius=max(3, size // 8)))
    composed = Image.alpha_composite(canvas, glow)
    fg = trim_and_fit(logo, size, size, max_ratio=0.76)
    return Image.alpha_composite(composed, fg).convert("RGBA")


def derive_surfaces(bg_hex: str) -> Tuple[str, str]:
    r, g, b = hex_to_rgb(bg_hex)
    surface = rgb_to_hex((min(255, r + 14), min(255, g + 18), min(255, b + 26)))
    elevated = rgb_to_hex((min(255, r + 26), min(255, g + 33), min(255, b + 46)))
    return surface, elevated


def generate_css(
    app_name: str, primary_hex: str, accent_hex: str, bg_hex: str
) -> str:
    surface_hex, elevated_hex = derive_surfaces(bg_hex)
    return f"""/*
 * Auto-generated by scripts/apply_brand.py from brand.json
 * Brand: {app_name}
 * Do not hardcode brand colors here manually; edit brand.json and re-run apply_brand.py.
 */

:root {{
    --brand-primary: {primary_hex};
    --brand-accent: {accent_hex};
    --brand-bg: {bg_hex};
    --brand-surface: {surface_hex};
    --brand-surface-elevated: {elevated_hex};
    --brand-text: #F8FAFC;
    --brand-text-muted: #94A3B8;
}}

html,
body,
body.dark,
#mainContainer,
.YouPHPFlix2,
.container-fluid,
.panel,
.panel-default,
.panel-body,
.list-group-item,
.modal-content {{
    background-color: var(--brand-bg) !important;
    color: var(--brand-text) !important;
}}

/* Top Navbar & Branded Logo */
.navbar,
.navbar-default,
#mainNavBar {{
    background: linear-gradient(180deg, rgba(11, 15, 23, 0.98) 0%, rgba(11, 15, 23, 0.86) 100%) !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
    backdrop-filter: blur(10px);
}}

.navbar-brand img,
#mainNavBar .navbar-brand img {{
    max-height: 40px !important;
    width: auto !important;
    object-fit: contain;
}}

/* Hero Spotlight Banner (YouPHPFlix2) */
.YouPHPFlix2 .poster,
.YouPHPFlix2 #bigVideo,
.YouPHPFlix2 .bigVideoContainer {{
    background-color: var(--brand-surface) !important;
    border-radius: 14px;
    overflow: hidden;
    position: relative;
}}

.YouPHPFlix2 .poster::after,
.YouPHPFlix2 #bigVideo::after {{
    content: "";
    position: absolute;
    inset: 0;
    background: linear-gradient(90deg, rgba(11, 15, 23, 0.92) 0%, rgba(11, 15, 23, 0.50) 50%, transparent 100%),
                linear-gradient(0deg, var(--brand-bg) 0%, transparent 45%);
    pointer-events: none;
}}

/* Poster Cards: 1.05x Smooth Hover/Focus Zoom + High-Contrast Accent Focus Ring */
.YouPHPFlix2 .thumbsImage,
.YouPHPFlix2 .carousel-cell,
.galleryVideo,
.videosDetails .thumbsImage,
.brand-poster-card {{
    position: relative;
    border-radius: 10px !important;
    overflow: hidden;
    background-color: var(--brand-surface) !important;
    transition: transform 200ms cubic-bezier(0.22, 1, 0.36, 1),
                box-shadow 200ms ease,
                border-color 200ms ease !important;
    border: 2px solid transparent;
}}

.YouPHPFlix2 .thumbsImage:hover,
.YouPHPFlix2 .thumbsImage:focus-within,
.YouPHPFlix2 .carousel-cell:hover,
.YouPHPFlix2 .carousel-cell:focus-within,
.galleryVideo:hover,
.galleryVideo:focus-within,
.brand-poster-card:hover,
.brand-poster-card:focus-within {{
    transform: scale(1.05) !important;
    z-index: 20;
    border-color: var(--brand-accent) !important;
    box-shadow: 0 0 0 3px var(--brand-accent), 0 14px 32px rgba(0, 0, 0, 0.65) !important;
}}

a:focus-visible,
button:focus-visible,
.btn:focus-visible,
input:focus-visible,
[tabindex]:focus-visible {{
    outline: 3px solid var(--brand-accent) !important;
    outline-offset: 2px !important;
}}

/* Primary Brand CTAs */
.btn-primary,
.btn-danger,
.YouPHPFlix2 .btn-play,
.brand-cta-primary {{
    background-color: var(--brand-primary) !important;
    border-color: var(--brand-primary) !important;
    color: #FFFFFF !important;
    font-weight: 700;
    border-radius: 8px;
    transition: transform 160ms ease, box-shadow 160ms ease;
}}

.btn-primary:hover,
.btn-primary:focus,
.YouPHPFlix2 .btn-play:hover,
.brand-cta-primary:hover {{
    transform: scale(1.05);
    box-shadow: 0 0 0 3px var(--brand-accent);
}}

/* Continue Watching Progress Bars */
.progress,
.progressVideo,
.YouPHPFlix2 .progress {{
    background-color: rgba(255, 255, 255, 0.22) !important;
    height: 5px !important;
    border-radius: 999px !important;
    overflow: hidden;
}}

.progress-bar,
.progressVideo .progress-bar,
.YouPHPFlix2 .progress-bar {{
    background: linear-gradient(90deg, var(--brand-primary) 0%, var(--brand-accent) 100%) !important;
}}

/* Translator / Narrator Corner Pill Badge (CustomPlatform Plugin) */
.custom-platform-translator-badge,
.translator-badge {{
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.02em;
    color: #FFFFFF !important;
    background: rgba(11, 15, 23, 0.88);
    border: 1px solid var(--brand-accent);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.45);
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
    border-color: var(--brand-accent);
    font-size: 13px;
    padding: 5px 14px;
    margin: 6px 0;
}}

/* Subscriber Paywall Banner */
.custom-platform-paywall {{
    background: var(--brand-surface);
    border: 1px solid var(--brand-accent);
    border-radius: 16px;
    padding: 28px;
    color: var(--brand-text);
    text-align: center;
    max-width: 600px;
    margin: 32px auto;
}}
"""


def main() -> int:
    repo_root = Path(__file__).resolve().parent.parent
    brand_json_path = repo_root / "brand.json"
    if not brand_json_path.exists():
        sys.stderr.write(f"ERROR: Missing {brand_json_path}\n")
        return 1

    brand: Dict[str, object] = json.loads(brand_json_path.read_text(encoding="utf-8"))
    app_name = str(brand.get("app_name", "Agasobanuye Stream")).strip() or "Agasobanuye Stream"
    domain = str(brand.get("domain", "stream.yourdomain.com")).strip()
    logo_rel = str(brand.get("logo_source_path", "brand/logo.png")).strip()
    bg_hex = normalize_hex(str(brand.get("background_hex", DEFAULT_BACKGROUND_HEX)), DEFAULT_BACKGROUND_HEX)
    primary_cfg = str(brand.get("primary_hex", "AUTO")).strip().upper()
    accent_cfg = str(brand.get("accent_hex", "AUTO")).strip().upper()

    logo_path = repo_root / logo_rel
    if not logo_path.exists():
        sys.stderr.write(f"ERROR: Logo file not found at {logo_path}\n")
        return 1

    logo = Image.open(logo_path).convert("RGBA")
    auto_primary, auto_accent = extract_colors_from_logo(logo, bg_hex)
    primary_hex = auto_primary if primary_cfg == "AUTO" else normalize_hex(primary_cfg, auto_primary)
    accent_hex = auto_accent if accent_cfg == "AUTO" else normalize_hex(accent_cfg, auto_accent)

    brand_img_dir = repo_root / "view" / "img" / "brand"
    brand_img_dir.mkdir(parents=True, exist_ok=True)

    # 1. Generate PWA & web icons
    icon_512 = make_square_icon(logo, 512, bg_hex, primary_hex)
    icon_192 = make_square_icon(logo, 192, bg_hex, primary_hex)
    apple_icon = make_square_icon(logo, 180, bg_hex, primary_hex)
    favicon_src = make_square_icon(logo, 64, bg_hex, primary_hex)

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

    # 2. Generate resized navbar & splash logos
    rgba_trimmed = logo.convert("RGBA")
    bbox = rgba_trimmed.getbbox()
    if bbox:
        rgba_trimmed = rgba_trimmed.crop(bbox)

    nav_h = 64
    nav_w = max(1, int(round(rgba_trimmed.width * (nav_h / rgba_trimmed.height))))
    rgba_trimmed.resize((nav_w, nav_h), Image.Resampling.LANCZOS).save(
        brand_img_dir / "logo-navbar.png", "PNG"
    )
    trim_and_fit(logo, 512, 512, max_ratio=0.86).save(
        brand_img_dir / "logo-splash.png", "PNG"
    )

    # 3. Generate root manifest.json
    short_name = app_name[:12].strip() if len(app_name) > 12 else app_name
    manifest = {
        "name": app_name,
        "short_name": short_name,
        "description": f"{app_name} — Cinema & Agasobanuye Streaming",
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

    # 4. Generate view/css/brand-theme.css
    css_path = repo_root / "view" / "css" / "brand-theme.css"
    css_path.parent.mkdir(parents=True, exist_ok=True)
    css_path.write_text(
        generate_css(app_name, primary_hex, accent_hex, bg_hex), encoding="utf-8"
    )

    # 5. Write resolved tokens JSON for PHP helpers (zero hardcoded hex/name in PHP)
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
    print(f"[brand] Logo Source   : {logo_path}")
    print(f"[brand] Background    : {bg_hex}")
    print(f"[brand] Primary Color : {primary_hex} (config={primary_cfg})")
    print(f"[brand] Accent Color  : {accent_hex} (config={accent_cfg})")
    print("[brand] Generated PWA icons, navbar/splash logos, manifest.json, and view/css/brand-theme.css.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
