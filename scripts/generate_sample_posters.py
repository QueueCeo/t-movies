#!/usr/bin/env python3
"""
Generate local dark-cinema widescreen backdrops (<fn>.jpg, 1280x720) and
portrait posters (<fn>_portrait.jpg, 600x900) for temporary Queue Movies sample titles.

Zero external image URLs. Uses Pillow + brand.json tokens.
"""

from __future__ import annotations

import json
import math
import os
import sys
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont

REPO_ROOT = Path(__file__).resolve().parent.parent
BRAND_JSON = REPO_ROOT / "brand.json"
VIDEOS_DIR = REPO_ROOT / "videos"

SAMPLE_TITLES = [
    {
        "filename": "qm_sample_shadow_kigali",
        "title": "SHADOW OF KIGALI",
        "subtitle": "AGASOBANUYE • ACTION THRILLER",
        "translator": "ROCKY",
        "year": "2026",
        "accent": (228, 52, 37),
        "glow": (84, 210, 242),
    },
    {
        "filename": "qm_sample_dragon_blade_ep1",
        "title": "DRAGON BLADE",
        "subtitle": "S1:E1 • THE EMBERS AWAKEN",
        "translator": "SANKARA",
        "year": "2026",
        "accent": (217, 119, 6),
        "glow": (245, 158, 11),
    },
    {
        "filename": "qm_sample_dragon_blade_ep2",
        "title": "DRAGON BLADE",
        "subtitle": "S1:E2 • CROSSING THE IRON PASS",
        "translator": "SANKARA",
        "year": "2026",
        "accent": (194, 65, 12),
        "glow": (251, 146, 60),
    },
    {
        "filename": "qm_sample_dragon_blade_ep3",
        "title": "DRAGON BLADE",
        "subtitle": "S1:E3 • CITADEL OF GLASS",
        "translator": "SANKARA",
        "year": "2026",
        "accent": (180, 83, 9),
        "glow": (56, 189, 248),
    },
    {
        "filename": "qm_sample_steel_horizon",
        "title": "STEEL HORIZON",
        "subtitle": "SCI-FI ACTION • HD",
        "translator": "PK",
        "year": "2025",
        "accent": (37, 99, 235),
        "glow": (84, 210, 242),
    },
    {
        "filename": "qm_sample_nyamirambo_trouble",
        "title": "BIG TROUBLE IN NYAMIRAMBO",
        "subtitle": "COMEDY • AGASOBANUYE",
        "translator": "JUNIOR GITI",
        "year": "2026",
        "accent": (16, 185, 129),
        "glow": (52, 211, 153),
    },
    {
        "filename": "qm_sample_midnight_protocol",
        "title": "MIDNIGHT PROTOCOL",
        "subtitle": "ESPIONAGE • ACTION",
        "translator": "ROCKY",
        "year": "2025",
        "accent": (190, 18, 60),
        "glow": (251, 113, 133),
    },
    {
        "filename": "qm_sample_kigali_heist",
        "title": "KIGALI HEIST",
        "subtitle": "CRIME SERIES • AGASOBANUYE",
        "translator": "SANKARA",
        "year": "2026",
        "accent": (147, 51, 234),
        "glow": (192, 132, 252),
    },
    {
        "filename": "qm_sample_last_samurai_kivu",
        "title": "GUARDIAN OF LAKE KIVU",
        "subtitle": "MARTIAL ARTS • ACTION",
        "translator": "PK",
        "year": "2025",
        "accent": (14, 116, 144),
        "glow": (84, 210, 242),
    },
    {
        "filename": "qm_sample_taxi_express",
        "title": "TAXI EXPRESS 250",
        "subtitle": "COMEDY • FAMILY",
        "translator": "JUNIOR GITI",
        "year": "2025",
        "accent": (234, 88, 12),
        "glow": (253, 186, 116),
    },
    {
        "filename": "qm_sample_iron_convoy",
        "title": "IRON CONVOY",
        "subtitle": "HIGH-OCTANE ACTION",
        "translator": "ROCKY",
        "year": "2026",
        "accent": (185, 28, 28),
        "glow": (248, 113, 113),
    },
    {
        "filename": "qm_sample_laugh_factory",
        "title": "WEEKEND AT KIMIRONKO",
        "subtitle": "COMEDY • AGASOBANUYE",
        "translator": "PK",
        "year": "2026",
        "accent": (219, 39, 119),
        "glow": (244, 114, 182),
    },
]


def load_font(size: int, bold: bool = True) -> ImageFont.FreeTypeFont | ImageFont.ImageFont:
    candidates = [
        "C:/Windows/Fonts/segoeuib.ttf" if bold else "C:/Windows/Fonts/segoeui.ttf",
        "C:/Windows/Fonts/arialbd.ttf" if bold else "C:/Windows/Fonts/arial.ttf",
        "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf" if bold else "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
    ]
    for path in candidates:
        if os.path.exists(path):
            try:
                return ImageFont.truetype(path, size)
            except OSError:
                continue
    return ImageFont.load_default()


def wrap_lines(draw: ImageDraw.ImageDraw, text: str, font: ImageFont.ImageFont, max_width: int) -> list[str]:
    words = text.split()
    lines: list[str] = []
    cur = ""
    for w in words:
        trial = (cur + " " + w).strip()
        bbox = draw.textbbox((0, 0), trial, font=font)
        if bbox[2] - bbox[0] <= max_width or not cur:
            cur = trial
        else:
            lines.append(cur)
            cur = w
    if cur:
        lines.append(cur)
    return lines[:3]


def render_cinema_artwork(
    width: int,
    height: int,
    title: str,
    subtitle: str,
    translator: str,
    year: str,
    accent: tuple[int, int, int],
    glow: tuple[int, int, int],
    brand_name: str,
    portrait: bool = False,
) -> Image.Image:
    base = (11, 15, 23)
    img = Image.new("RGB", (width, height), base)
    px = img.load()

    # Smooth cinema radial + diagonal lighting backdrop
    cx = int(width * (0.68 if not portrait else 0.55))
    cy = int(height * (0.34 if not portrait else 0.30))
    max_r = math.hypot(width, height) * 0.68

    for y in range(height):
        for x in range(width):
            dist = math.hypot(x - cx, y - cy)
            t = max(0.0, 1.0 - dist / max_r)
            t2 = t * t
            # Secondary subtle glow bottom-right
            d2 = math.hypot(x - width * 0.85, y - height * 0.78)
            g = max(0.0, 1.0 - d2 / (max_r * 0.85)) ** 2 * 0.28
            # Dark vignette bottom & left
            vx = min(1.0, (x / max(1, width)) * 1.6)
            vy = min(1.0, (1.0 - y / max(1, height)) * 1.45)
            vig = 0.25 + 0.75 * (vx * 0.45 + vy * 0.55)
            r = int(min(255, (base[0] + accent[0] * t2 * 0.62 + glow[0] * g) * vig))
            gr = int(min(255, (base[1] + accent[1] * t2 * 0.62 + glow[1] * g) * vig))
            b = int(min(255, (base[2] + accent[2] * t2 * 0.62 + glow[2] * g) * vig))
            px[x, y] = (r, gr, b)

    overlay = Image.new("RGBA", (width, height), (0, 0, 0, 0))
    draw = ImageDraw.Draw(overlay)

    # Geometric cinema light beams / horizon rings
    for idx, radius in enumerate([int(min(width, height) * 0.42), int(min(width, height) * 0.62)]):
        alpha = 46 - idx * 16
        draw.ellipse(
            (cx - radius, cy - radius, cx + radius, cy + radius),
            outline=(glow[0], glow[1], glow[2], alpha),
            width=3,
        )

    # Subtle diagonal spotlight bar
    draw.polygon(
        [
            (int(width * 0.45), 0),
            (int(width * 0.75), 0),
            (int(width * 0.50), height),
            (int(width * 0.28), height),
        ],
        fill=(accent[0], accent[1], accent[2], 24),
    )

    # Bottom gradient scrim for legible title area
    scrim_top = int(height * (0.48 if portrait else 0.45))
    for y in range(scrim_top, height):
        ratio = (y - scrim_top) / max(1, height - scrim_top)
        alpha = int(225 * (ratio ** 1.35))
        draw.line([(0, y), (width, y)], fill=(11, 15, 23, alpha))

    # Subtle stylized cinema horizon + emblem accents (clean artwork without duplicating live HTML pills)
    pad = int(width * 0.065)
    bar_y = int(height * (0.60 if portrait else 0.64))
    draw.rectangle((pad, bar_y, pad + int(width * 0.14), bar_y + 5), fill=(accent[0], accent[1], accent[2], 210))

    # Subtle embossed cinema title watermark in lower safe area (only on portrait cards; hero backdrop stays clean)
    if portrait:
        f_title = load_font(int(height * 0.064), bold=True)
        lines = wrap_lines(draw, title, f_title, width - pad * 2)
        line_h = int(height * 0.074)
        total_h = len(lines) * line_h
        title_y = height - pad - total_h - int(height * 0.06)
        for i, line in enumerate(lines):
            ly = title_y + i * line_h
            draw.text((pad + 2, ly + 3), line, font=f_title, fill=(0, 0, 0, 180))
            draw.text((pad, ly), line, font=f_title, fill=(245, 247, 250, 235))

    composed = Image.alpha_composite(img.convert("RGBA"), overlay).convert("RGB")
    return composed


def main() -> int:
    brand_name = "Queue Movies"
    if BRAND_JSON.is_file():
        try:
            data = json.loads(BRAND_JSON.read_text(encoding="utf-8"))
            if isinstance(data, dict) and data.get("app_name"):
                brand_name = str(data["app_name"])
        except Exception:
            pass

    generated = 0
    for item in SAMPLE_TITLES:
        fn = item["filename"]
        out_dir = VIDEOS_DIR / fn
        out_dir.mkdir(parents=True, exist_ok=True)

        backdrop = render_cinema_artwork(
            1280,
            720,
            item["title"],
            item["subtitle"],
            item["translator"],
            item["year"],
            item["accent"],
            item["glow"],
            brand_name,
            portrait=False,
        )
        backdrop.save(out_dir / f"{fn}.jpg", format="JPEG", quality=88, optimize=True)

        portrait = render_cinema_artwork(
            600,
            900,
            item["title"],
            item["subtitle"],
            item["translator"],
            item["year"],
            item["accent"],
            item["glow"],
            brand_name,
            portrait=True,
        )
        portrait.save(out_dir / f"{fn}_portrait.jpg", format="JPEG", quality=88, optimize=True)
        generated += 1

    print(f"[sample_posters] Generated {generated} widescreen + portrait cinema poster pairs in {VIDEOS_DIR}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
