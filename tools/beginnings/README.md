# Early beginnings

The page at /early-beginnings/ (src/BeginningsPage.php). Its words are in `beginnings/page.html`, by hand.

- `scenes.py` draws the scenes (`beginnings/*.svg`). Run it after changing a drawing.
- The July pictures (`then-*`, `street-1`, `hell-1`, `july`) are the game's first commit (208509b9b18c) started up again. `street-2` and `hell-2` are bb7351e17d1e, `street-3` is 4dba794fa3bb, `street-4` is v0.1.0, and the rest is the game of December 30, 2026. Unpack one with `git archive <commit> public`, serve it, and open `?fresh=1&autostart=1&timedemo=day` with `streetdemo=GLI2V0UN7RD1T2J&streetx=2350` (Hechey Track) or a quest's own `questdemo` or `paradise`.
- The character in every picture is today's default. The July game used pictures of real players' characters, which were taken out of the history: never put them back.
- The people in the last scene are made up (js/avatar-looks.js `randomVectorFields`).
- The changes in a day are `git log` counts of the game.
