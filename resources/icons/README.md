# Anvil Books' icons

The finished icon files, and nothing else: they are drawn and made outside this repository, with the same tools as Anvil Keep's, so the two products' icons never drift apart. `product.json` names this folder (`icons.folder`) and the tile color (`icons.tile`), and the app checks at start that every file below is here and that each PNG is the size its name says.

| File | Use |
|---|---|
| `anvil-books.svg` | The app icon: an open book on an anvil, white on a navy tile (`#0b2a4f`). The tiled icon on dark pages, the sign-in panel and the browser tab. |
| `anvil-books-small.svg` | The same drawn for 16 to 32 px: the anvil larger in its tile. The sidebar, beside the name. |
| `anvil-books-mark.svg` | The anvil and book without the tile, in the tile color, for light pages beside the name. |
| `anvil-books-<size>.png` | 16, 24 and 32 (from the small drawing); 48, 64, 128, 180, 192, 256, 512 and 1024 (from the full icon). The web manifest uses 192 and 512, Apple's home screen 180; the desktop menu entries use the rest. |
| `anvil-books.ico` | Windows: 16 to 256 in one file, for the installer and the shortcuts. |
| `favicon.ico` | 16, 32 and 48: the lighter icon a browser asks for at `/favicon.ico`. |

How they were made: the SVGs are written by a small script from one drawing of the anvil shared with Anvil Keep, and the PNGs and Windows icons are rendered from them by Chrome (transparent outside the tile; the ICO files hold PNG images). To change an icon, change the drawing there, make the set again, and copy the finished files here.
