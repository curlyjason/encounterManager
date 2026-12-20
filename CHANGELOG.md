# What's new in Encounter Manager

Each release lists what changed. Newest first.

<!-- new releases go below this line -->

## 2.7.3 — 2026-12-19

### Security fixes for shared libraries

This release tightens up the shared monster library, on the server and in the app.

- **Safer stat blocks:** custom monsters can't carry script into other people's apps any more. The library takes anything beyond simple formatting (bold, italic, line breaks) out of custom stat blocks when they're saved, and cleans the ones already there. Encounter Manager now shows only plain formatting in any stat block.
- **Daily limits hold:** sending many Claude reads or picture requests at once can no longer get past the daily limit. Members now get one request at a time.
- **Steadier server:** oversized requests are turned away, busy moments no longer cause "database is locked" errors, and errors stay in the server's log instead of showing in replies.
- **Private stays private:** other members no longer see your private custom monsters in the environment lists.
- Each member can have up to 25 pictures waiting for approval.

**Library admins:** update the server: in its folder, run `git pull`, then `composer install --no-dev` in `server/` (for a security update to a package it uses).

## 2.7.2 — 2026-12-06

### Average, max or rolled HP

When you add a monster from the search, you can choose how much HP it gets:

- The search shows each monster's hit dice next to its HP, for example **HP 7 (2d6)**.
- Pick a monster, and three buttons appear next to the HP box: **Average** (the stat block's number), **Max** (the most the dice can roll) and **Roll**. Hover over one to see its number.
- With **Roll**, each monster in a group gets its own HP, so four goblins might have 12, 6, 11 and 4.
- Encounter Manager remembers the one you used last.

About 2,800 of the 3,141 monsters list their hit dice. For the rest, and for anything you type in yourself, HP works as before. No library server update is needed.

## 2.7.1 — 2026-12-06

### Tooltips

- Tooltips now show up quickly in a styled bubble across the app, instead of the browser's slow grey box. They also show when you move to a button with the keyboard (Tab), and Escape hides them.
- **Monsters → Browse:** every filter, column heading and button says what it does. Hover over an environment to see what it covers (for example, Grassland: plains, prairies, farmland and steppes). In the sidebar, the environment buttons also say whether a click adds or removes it.
- **Encounters:** the **Duplicate** and **Delete** buttons say what they do. Duplicate copies the combatants at full hit points with no initiative rolled. Delete removes the encounter and all its combatants, and asks first.

No library server update is needed.

## 2.7.0 — 2026-12-06

### New: the Monsters page

The **Monsters** button (above Setup in the encounter list) opens one page for everything about monsters, with three tabs:

- **Browse:** every monster in your library, with filters for name, CR range, type, environment, source, legendary, has art and custom. Click a column heading to sort. Click a monster to see its stat block beside the list; ↑ and ↓ step through them. The list loads more as you scroll, and the page remembers your filters.
- **Create:** your custom monsters, Read with Claude and Create with Claude (what used to be the Custom monsters page).
- **Images:** monster art (what used to be the Monster images page).

### New: find monsters by where they live

Monsters now have environments: Arctic (ice and snow), Coastal, Desert, Forest, Grassland (plains), Hill, Jungle, Mountain, Swamp, Underdark (caves), Underwater (sea, lakes, rivers), Urban, Ruins & dungeons, Planar, and Any.

- Pick one in the **Browse** filters to see what lives there. Monsters marked **Any** show up wherever you look.
- To fix a monster's environments, open it and click them under **Where it lives** at the top of its stat block, then **Save**. Everyone in the library gets the change on their next sync. **Earlier versions** lets you put back an older set.
- Where they come from: the 2014 SRD's own tags, the same tags for same-named monsters in other books, and (if your library's admin has run it) Claude's suggestions for the rest. Each monster says which.

Library admins: update the server (`git pull` in its folder). The free tags appear the first time someone opens Monsters. To fill in the rest, click **Fill them in with Claude** on the Browse tab (about $2–4 on the library's Anthropic account, once). Environments need a library; without one, Browse still lists every monster.

## 2.6.0 — 2026-12-06

### New: create a monster with Claude

If your library offers **Read with Claude**, the Custom monsters page now also has **Create with Claude…**. Describe the monster you want and Claude designs a new one for you.

- Say what it is, how it fights and anything it must have, for example "a swamp hag who rides a giant snapping turtle and curses travelers with rot". Pick a challenge rating, or let Claude choose one.
- Claude designs an original 2024-style stat block balanced for that CR, and it opens in the editor. Check the numbers, change anything you like, then save. Claude's notes on how it balanced the monster show above the editor.
- Monsters Claude designs start out shared with **Everyone in the library**, since they're your own. Switch to **Only me** to keep one to yourself.
- Each one counts as one of your daily reads with Claude.

Library admins: update the server (`git pull` in its folder) to turn this on. Until you do, the button stays hidden and Read with Claude works as before.

## 2.5.0 — 2026-12-05

### New: monster art shared through your library

If you're in a shared monster library, its monster art now lives there too: everyone in the group sees the same pictures, and new ones arrive on your next sync, with no update needed.

- Add art as before: **+ Add art** on any stat block. Art you can share (your own, CC0, CC BY, CC BY-SA or AI-generated) is sent to the library.
- Whoever runs the library approves new art. Until then you see yours, marked **waiting for an admin to approve it**. If it isn't approved, it stays on your computer for you, with the admin's note.
- **Personal use only** art still never leaves your computer.
- Admins: the **Monster images** page lists art **Waiting for approval**, with **Approve** and **Turn down**. It also offers to send art you made before joining, and (once) to copy the app's GitHub collection into the library.
- Not in a library? Nothing changes: you still get the shared collection from GitHub.

### New: AI art without an OpenAI account

If your library's owner has added an OpenAI key, **+ Add art → Generate with AI** works for everyone in the group, with no OpenAI account of your own. The art form shows how many pictures you have left today. Pictures you keep go through approval like any other art.

You can still use your own OpenAI key from **⚙ Setup** if you're not in a library (or yours doesn't offer AI art).

## 2.4.0 — 2026-12-05

### New: a shared monster library

A group can now share one library of monsters and spells, kept on a small server run by one of you. Everyone's copy of Encounter Manager syncs from it, so you all see the same monsters, the same spells and each other's custom monsters.

- To join, ask whoever runs the library for an **invite link**. Open **⚙ Setup → Shared monster library**, paste the link into **Have an invite?** and click **Join**. Your copy downloads the library (a minute the first time) and keeps itself up to date after that.
- Whoever runs the library adds people from the **People** list in the same place: **Invite someone** makes a one-time link that's good for 7 days.
- Not in a group? Nothing changes: the 5e Artisanal Database on your computer works as before.

### New: custom monsters

Open **Custom monsters** in the sidebar (it needs a shared library).

- **+ New monster** opens a form: name, type, AC, HP, ability scores, traits, actions and the rest, with the stat block drawn as you type. **Save to the library** and it's in monster search straight away.
- Prefer writing the stat block yourself? The **Markdown** tab takes the same format as the 5e Artisanal Database.
- **Add from files…** takes the `.js` and `.md` stat block files you already have, many at once.
- Each monster is shared with **Everyone in the library** or kept to **Only me**. Only the person who made a monster (or an admin) can change it; others can make their own copy.
- Custom monsters' stat blocks have an **Edit** link back to the form.

### New: read a stat block with Claude

On the **Custom monsters** page, **Read with Claude…** copies a monster for you from a **screenshot or photo** (paste it with ⌘V / Ctrl+V), a **PDF**, a **web page** or **pasted text**. It fills in the form; you check it and save.

- It uses the library's Anthropic account, so you don't need one of your own. There's a limit of 20 reads a day per person.
- Monsters it reads start as **Only me**. Share them only if they're yours or openly licensed.
- Pages you have to sign in to (like D&D Beyond) won't work: take a screenshot instead.

## 2.3.1 — 2026-11-25

### New

- Encounter Manager has its own icon in browser tabs and bookmarks: the turn order, in the app's purple. It's also used if you add the app to a phone or tablet home screen.

## 2.3.0 — 2026-11-25

### New: spell details on hover

Spells in stat blocks are underlined. Hover over one (or tap it) to see the whole spell: level, casting time, range, components, duration and description. Each monster gets the spell from its own book, so a 2024 monster shows the 2024 version. Needs the 5e Artisanal Database.

### New: stat block on each turn

With **Stat block each turn** ticked (next to the turn buttons), Next and Prev show the stat block of whoever's turn it is.

### New: player character blocks

PCs now have a stat block too: level, player, AC, current HP, initiative, conditions and notes, with buttons to open their **character sheet** and their **Notion page**. Sheet links come from your Notion **Link** column when you use **Add party** or **Refresh PCs**, or you can paste one into the block.

### Changed

- Hide the encounter list with **«** (or the **[** key) to give the encounter more room; **»** brings it back.
- **⚙ Setup** stays at the bottom of the sidebar while the page scrolls.

## 2.2.0 — 2026-11-25

### New: generate monster art with AI

- Open **⚙ Setup** and scroll to **Generate monster art with AI**. Paste an OpenAI API key (from platform.openai.com/api-keys), pick the image model and a default quality, and click **Save**.
- On any stat block, click **+ Add art**: a **Generate with AI** box describes the monster for you. Change the description if you like, pick a quality, and click **Generate**.
- You see the picture before anything is saved. Click **Save** to keep it, or **Generate again** to try another.
- Pictures are paid by your own OpenAI account: roughly 1¢ (low), 5¢ (medium) or 20¢ (high) each. You only pay for pictures you generate.
- Generated pictures are labeled AI-generated with the model's name, and can be shared like any other art.
- Your key is stored only on your computer.

### The shared collection has begun

The first monster art is in: **Hobgoblin** and **Mage**. Open their stat blocks to see them.

## 2.1.0 — 2026-11-25

### New: stat blocks

- Click the **book icon** next to any monster (or a waiting group) to see its stat block. In monster search, **stat block** lets you look before you add.
- Show them in a **side bar**, an **expanded row**, a **pop-up** or a **new tab**: switch with the buttons at the top of any stat block. Your choice is remembered.
- Full stat blocks come from the 5e Artisanal Database. Notion-only monsters show their numbers and a link to their Notion page.
- Monsters already in your encounters are matched to their stat block the first time you open them.

### New: monster images, shared by everyone

- Click **+ Add art** on a stat block, then drop an image, paste one, or paste its web address. **Find art ↗** searches for one.
- Every image is shrunk to 512 px and saved as WebP, so each is tiny.
- Say where each image is from. **Personal use only** images stay on your computer; others can be shared.
- Share yours from the new **Monster images** page (in the sidebar): **Download my new images** makes a small zip to send in. Once added to the collection, everyone sees them automatically, without an update.
- You can also add a whole folder of art or tokens at once; files are matched to monsters by name.
- Monsters without art show an icon for their creature type.

## 2.0.0 — 2026-11-25

### New: monsters from the 5e Artisanal Database

If you have Sly Flourish's **5e Artisanal Database** (a Patreon reward) on your computer, monster search can now use its 3,000+ monsters instead of a Notion monster database.

- Open **⚙ Setup** and scroll to **Monsters from the 5e Artisanal Database**. Click **Find it**, or type or drag in its folder, then **Use this folder**.
- Search by name and CR as before. Legendary monsters are marked **LEG**, and your own custom monsters from its `monsters/custom` folder are included.
- Each result has a **stat block ↗** link that opens the monster's full page. Encounter Manager shows these pages itself, so nothing else needs setting up.
- Many monsters appear in several books (the 2014 and 2024 rules, Black Flag, Level Up, Tome of Beasts…). The source under each result tells them apart.

### Changed

- **While a 5e Artisanal Database folder is set, monster search no longer looks in Notion.** Your Notion monster settings are kept; click **Stop using it** in Setup to switch back.
- Campaigns and PCs still come from Notion, exactly as before.

## 1.0.0 — 2026-11-22

The first shared release.

- **Combat tracker:** initiative, HP with temporary HP, conditions, rounds, pause and stop.
- **Notion:** load each campaign's party, refresh their stats, and search your monster database by name and CR.
- **Waves:** keep monsters waiting and bring some or all of them into initiative mid-fight.
- **Wound states:** Bloodied, Death's Door, Unconscious and Dead, with a Fallen list and a red fade when someone dies.
- **Difficulty meter:** 2024 DMG encounter budgets, with an adjustable multiplier (default ×1.5).
- **Setup wizard:** connects Notion, finds your databases, matches columns and adds missing ones.
- **Updates:** the app tells you when a new version is out and installs it in one click.
