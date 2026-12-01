# Vault Warp color palette

Sampled from `assets/vault_warp_logo.jpeg` (1254×1254) on 2026-11-30.
Author: Doug Hesseltine. Version: 1.2.0.

The mark is a shield that runs from cyan on the left to green on the right, on a dark blue field. The wordmark is navy for “Vault” and green for “Warp.” These are the two brand colors. Cyan is the third accent. Do not add a rainbow.

## Measured colors

| Role | Hex | Where it was sampled |
|---|---|---|
| Vault navy | `#003575` | Median color of the word “Vault” |
| Vault deep | `#012e65` | Darker pixels in “Vault” |
| Ink | `#02142c` | Darkest shield interior |
| Cyan | `#029ae5` | Left side of the shield |
| Warp green | `#01bf69` | Median color of the word “Warp” |
| Warp deep | `#0aad54` | Darker pixels in “Warp” |
| Check green | `#37d04a` | Most common saturated color in the file (the check badge) |
| Foam | `#e7f6ee` | Pale green lifted from the logo’s light edge, for panels |
| Paper | `#f3faf6` | Near-white wash |
| Line | `#c5ddd4` | Cool border mixed from the foam and the navy |

## How the screens use them

Defined on `.vault-warp-wrap` in `assets/admin.css`.

| Token | Hex | Use |
|---|---|---|
| `--vw-vault` | `#003575` | Headings, outlines, restore buttons |
| `--vw-deep` | `#012e65` | Tab bar, log, table header |
| `--vw-ink` | `#02142c` | Text on the green active tab and count badge |
| `--vw-cyan` | `#029ae5` | Available for a second accent. Progress tracks stay navy and green. |
| `--vw-warp` | `#01bf69` | Active tab, card top edge, active progress, page title underline |
| `--vw-warp-deep` | `#0aad54` | Finished steps and saved-state text |
| `--vw-foam` | `#e7f6ee` | Choice chips, setup panels, remote panels |
| `--vw-paper` | `#f3faf6` | Text on the dark tab bar and log |
| `--vw-line` | `#c5ddd4` | Card borders and progress tracks |
| `--vw-mist` | `#5d7380` | Secondary notes |
| `--vw-warn` | `#8a3b2c` | Warnings and delete. Not a logo color. |
| `--vw-warn-bg` | `#fff4f2` | Warning panel fill |

Report email uses the same navy (`#012e65`), green bar (`#01bf69`), and foam background (`#f3faf6`).
