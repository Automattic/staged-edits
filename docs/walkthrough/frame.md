---
version: draft
name: WordPress VIP — Frame (video / frame layer) for the Staged Edits walkthrough
description: >
  Video-first translation of the WordPress VIP AI-Kit (brand-os-assistant 0.6.0, vip-brand-ai-kit,
  generated 2026-10-06 from Automattic/brand-os-data). Atoms are quoted from the kit and are strict:
  VIP Black, white, warm off-white, gold as the only accent, Aktiv Grotesk, the approved monochrome
  logo. Sizes, spacing and motion are scaled for a 1920×1080 frame and are ours to tune.
unit: the frame — 1920×1080 at 30 fps
principle: atoms are sacred · composition is free · one high-impact moment per act
source:
  kit: the WordPress VIP AI-Kit (vip-brand-ai-kit), from Brand OS
  logos: brand-os-data dist/brand-ai-kits/wordpress-vip/assets/logo/ (byte-identical to brands/wordpress-vip/logo/)
  fonts: brand-os-data brands/wordpress-vip/fonts/Aktiv-Grotesk/ (Rg, It, Bd, BdIt static TTF only)

colors:
  # semantic role tokens (kit: "the four to reach for")
  brand-black: "#13191e"        # gray.100 — dark ground, primary text on light. Never true black.
  surface-white: "#ffffff"      # clean surface; text on VIP Black
  brand-accent: "#d8a45f"       # gold.30 — the only accent: highlights, emphasis, the one moment
  brand-accent-text: "#9a6014"  # gold.60 — gold for text on white / off-white
  # web-production neutrals (kit §2, theme.json snapshot) — used for light grounds and chrome
  background-primary: "#f5f2f1" # warm off-white, default light ground
  layer-1: "#fcfafa"            # cards, panels
  text-secondary: "#444140"
  text-helper: "#6a6766"
  text-inverse: "#fbfbfb"       # text on VIP Black
  border-2: "#514e4d"
  border-3: "#bfbcbb"
  border-4: "#d7d4d3"
  border-accent: "#ba7920"
  # support tints (kit §2) — status only, never decoration
  error-tint: "#ffdedb"
  warning-tint: "#ffe2c2"
  success-tint: "#d7efdf"
  info-tint: "#ddebf3"
  tag-red: { bg: "#ffd5ce", ink: "#ad221f" }      # "live / changed in public" marker
  tag-green: { bg: "#c6ead0", ink: "#006d29" }    # "staged / safe" marker

typography:
  # Aktiv Grotesk is the whole voice. The kit's VF, EX (expanded) and Semibold 600 files are NOT
  # available; we author at 400 and 700 only and never synthesize other weights or widths.
  # Mono: the kit says "system monospace for code". The renderer swaps system mono for a bundled
  # face, so we name IBM Plex Mono (bundled, OFL) explicitly as that stand-in.
  display-hero: { fontFamily: "Aktiv Grotesk", px: 128, weight: 700, lineHeight: 1.0,  tracking: "-0.025em" }
  display:      { fontFamily: "Aktiv Grotesk", px: 96,  weight: 700, lineHeight: 1.04, tracking: "-0.02em" }
  headline:     { fontFamily: "Aktiv Grotesk", px: 64,  weight: 700, lineHeight: 1.08, tracking: "-0.015em" }
  title:        { fontFamily: "Aktiv Grotesk", px: 44,  weight: 400, lineHeight: 1.15, tracking: "-0.01em" }
  lead:         { fontFamily: "Aktiv Grotesk", px: 36,  weight: 400, lineHeight: 1.3 }
  body:         { fontFamily: "Aktiv Grotesk", px: 30,  weight: 400, lineHeight: 1.4 }
  label:        { fontFamily: "Aktiv Grotesk", px: 22,  weight: 700, tracking: "0.12em", upper: true }   # support-text: uppercase + tracking
  caption:      { fontFamily: "Aktiv Grotesk", px: 24,  weight: 400, lineHeight: 1.35 }
  code:         { fontFamily: "IBM Plex Mono", px: 28,  weight: 400, lineHeight: 1.5 }
  code-small:   { fontFamily: "IBM Plex Mono", px: 22,  weight: 400, lineHeight: 1.5 }

spacing:
  frame-pad: "96px"        # inside the 90% action-safe box (96px ≈ 5% of 1920)
  title-safe: "192px / 108px"  # 80% title-safe insets, horizontal / vertical
  gap-sm: "16px"           # kit static large
  gap-md: "32px"           # kit static xx-large
  gap-lg: "56px"           # kit static xxx-large
  radius-sm: "8px"         # kit border-radius small
  radius-md: "16px"        # kit medium (static)
  radius-lg: "32px"        # kit large
  # No pill buttons: the kit documents no 80px pill for VIP.

shadows:
  # Kit "Medium" elevation, scaled up for video so it survives compression.
  card: "0 2px 4px rgba(0,0,0,0.06), 0 24px 48px rgba(0,0,0,0.14)"
  none: "none"

motion:
  # VIP has no motion.yaml; it inherits _automattic/motion.yaml. Those tokens are UI-scoped.
  # Video translation (ours): keep the easing curves exactly, stretch durations modestly.
  ease-default: "cubic-bezier(0.25, 0.1, 0.25, 1.0)"
  ease-enter:   "cubic-bezier(0.0, 0.0, 0.2, 1.0)"
  ease-exit:    "cubic-bezier(0.4, 0.0, 1.0, 1.0)"
  enter: "300–500ms, ease-enter"           # titles, cards, callouts
  exit: "200–300ms, ease-exit"
  hero-moment: "≤ 800ms, one per act"      # Act 1 live-page change, Act 2 title
  linear: "never, except a continuous cursor path or a progress bar"

components:
  logo-signature:
    asset: "assets/brand/wp-vip-logo-white.svg on brand-black · assets/brand/wp-vip-logo-black.svg on light grounds"
    minHeight: "64px on screen (kit default minimum 32px; doubled for 1080p)"
    clearSpace: "2× mark height preferred, 1.5× minimum, all sides"
    description: >
      The primary VIP logo only. Monochrome, never recolored, never gold-highlighted, no shadow,
      no gradient, no rotation, never assembled from text. No bare WordPress W, no Automattic
      portfolio symbol, no "Enterprise WordPress" lockup.
  title-card:
    backgroundColor: "{colors.brand-black}"
    textColor: "{colors.text-inverse}"
    typography: "{typography.display} + {typography.lead}"
    accent: "a single {colors.brand-accent} rule or word, never both"
    description: "Act cards and the Act 2 turn. Sentence case. One idea per line."
  screen-stage:
    backgroundColor: "{colors.background-primary} or {colors.brand-black}"
    frame: "browser chrome in {colors.layer-1} with {colors.border-4} hairline, {spacing.radius-md}"
    shadow: "{shadows.card}"
    description: >
      Real UI captured from this project's wp-env, placed as media. Punch-ins and highlight boxes
      sit on top; the capture itself is never retouched.
  callout:
    border: "4px solid {colors.brand-accent}"
    rounded: "{spacing.radius-sm}"
    label: "{typography.label} in {colors.brand-black} on {colors.brand-accent}"
    description: "Points at one thing in a capture. At most one gold callout on screen at a time."
  status-chip:
    live: "{colors.tag-red}"
    staged: "{colors.tag-green}"
    typography: "{typography.label}"
    description: "LIVE / STAGED markers over the editor and front end."
  flag-illustrative:
    typography: "{typography.label} at 18px"
    style: "{colors.brand-black} text on {colors.warning-tint}, {spacing.radius-sm}, top-right inside action-safe"
    text: "ILLUSTRATIVE"
    description: >
      Mandatory on any frame whose content is not a real capture from wp-env (drawn diagrams,
      simulated terminal timing, anything staged for the camera beyond the real product).
  terminal:
    backgroundColor: "{colors.brand-black}"
    textColor: "{colors.text-inverse}; prompt and command in {colors.brand-accent}"
    typography: "{typography.code}"
    rounded: "{spacing.radius-md}"
    description: "WP-CLI scenes. Output text is copied verbatim from a real run against wp-env."
---

# WordPress VIP — Frame

## Overview

The VIP register is **calm authority earned through scale**. On screen that means warm and
editorial rather than cool and corporate: VIP Black `#13191e` for dark grounds, warm off-white
`#f5f2f1` for light ones, white for surfaces, and gold `#d8a45f` as the single accent. Gold is
voltage; it marks the one thing that matters in a frame and nothing else.

Aktiv Grotesk carries every word. Headlines are 700, sentence case, tightly tracked; everything
else is 400. The kit's expanded cut (EX) and Semibold aren't available, so we don't fake them.

## Do

- Use the four semantic tokens first: brand-black, surface-white, brand-accent, brand-accent-text.
- Use `#9a6014` when gold has to be text on a light ground; `#d8a45f` only as a fill, rule or
  highlight, or as text on VIP Black.
- Keep the real product UI unretouched. Emphasis lives in overlays: callouts, punch-ins, dimming.
- Put the VIP logo on the Act 2 turn only, at ≥ 64px tall, with clear space.
- Write narration and on-screen copy in VIP voice: confident, composed, decisive, grounded. State
  what is true, then stop. Say "WordPress VIP", never "WP VIP".
- Flag anything that isn't a real capture with `ILLUSTRATIVE`.

## Don't

- No true black, no Automattic corporate blue, no gradients on content, no full-screen linear
  gradients on dark grounds (they band under H.264).
- No exclamation marks, hype, "proud/excited" filler, trend language or puns.
- No invented proof: no customer names, metrics, quotes or analyst claims (kit: messaging is a
  shell; proof needs separate approval).
- No photography, illustration or key art from the kit. Photography is "NOT READY — do not use";
  key art is "DRAFT — reference only, do not ship".
- No more than one gold callout on screen at once; no two hero moments in one act.
- Nothing about Workflows or Safe Publish shown as working. If they appear, they're labeled
  "Not built yet".

## Kit readiness carried into this film

| Domain | Kit status | How we use it |
| --- | --- | --- |
| Color | Approved (source exists) | Tokens above, strict |
| Typography | Ready, held by font/license gaps | Aktiv Grotesk Rg/Bd from brand-os-data; files stay out of git |
| Layout & spacing | Source exists | Scaled for 1080p |
| Identity & logo | Approved | Primary monochrome logo only |
| Voice & tone | Draft, needs VIP review for production copy | Directional; script goes to VIP review before external use |
| Messaging | Shell | No claims beyond what the plugin does |
| Motion | Inherited placeholder | Easing curves kept; durations translated for video (ours) |
| Photography | NOT READY | Not used |
| Illustration / key art | Placeholder / DRAFT | Not used |

## Open items for Brand Design

- Aktiv Grotesk license scope for a public video (rendered pixels, not the font file). The kit
  says to confirm with the VIP brand designer before external use.
