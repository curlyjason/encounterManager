# Encounter Manager Library (server)

The shared library of monsters, spells and (later) images that copies of Encounter Manager sync from.
It's a small PHP app with its own SQLite database. It isn't part of the app zip that players and DMs download.

## Needs

PHP 8.1+ with pdo_sqlite (and zlib for compressed responses). Any cheap PHP host works.

## Install

1. Upload the `server/` folder. Point the site's web root at `server/public/` (if the host can't do that,
   the `.htaccess` files in `lib/`, `bin/` and `data/` keep those folders private under Apache).
2. Make `server/data/` writable by the web server. The database `data/library.sqlite` is created on first use.
3. Optional: `server/config.php` returning `['name' => 'Our Library', 'data_dir' => '/path/outside/web/root']`.
4. Make yourself an admin key (over SSH, or run it locally and upload `data/library.sqlite`):

   ```
   php bin/user.php add "Your Name" --admin
   ```

   After that, add people from the app instead: connect to the library in **⚙ Setup → Shared monster library**
   with your admin key, and a **People** list appears there. **Invite someone** makes a one-time link (good for
   7 days) that they paste into their own Setup; their app trades it for a key of its own, so nobody has to
   pass keys around. **New link** does the same for someone who lost their key or has a new computer, and
   **Turn off** stops someone's access. (`bin/user.php` still works for all of this from the command line.)

## Keeping it locked down

- Only the people who run the server should be able to read its key file and data:
  `chmod 600 server/config.php` and `chmod 700` on the data folder. Back the data folder up now and then;
  it holds everyone's custom monsters, art and keys.
- After a `git pull` that changes `composer.lock`, run `composer install --no-dev` again (it brings in security fixes).
- Custom monsters may only use simple formatting HTML (bold, italic, line breaks); anything else is taken out when
  they're saved, so a stat block can't carry script into other people's apps.
- Members get one Claude or picture request at a time, counted against their daily limit from the moment it starts,
  and at most 25 images waiting for approval.

## Monster art

The library also holds the group's monster art (512 px WebP files in `<data_dir>/images/`). People add art from
any stat block in their app; an admin's goes in at once, everyone else's waits on the **Monster images** page,
where admins approve or turn it down (now **Monsters → Images**). Approved art reaches everyone on their next sync. "Personal use only" art
never leaves the computer it was added on. To start the collection from the app's GitHub art, an admin opens
**Monster images** and clicks **Copy them to the library** (until then, copies keep showing the GitHub art).

## Where monsters live (environments)

The library keeps each monster's environments (Arctic, Coastal, Desert, Forest, Grassland, Hill, Jungle, Mountain,
Swamp, Underdark, Underwater, Urban, Ruins & dungeons, Planar, Any) in its own tables (`monster_envs`, with every
earlier version in `env_history`), so importing a new Artisanal Database never touches them. People filter by them
on **Monsters → Browse** and anyone can change them there; copies pick up changes on their next sync.

The first time anyone asks, the library fills in what it can for free: the 2014 SRD's own tags
(`seed/srd-environments.json`), then the same tags for monsters of the same name in other books (about 1,160 in
all). If the library has an Anthropic key (below), an admin sees **Fill them in with Claude** on that page for
the rest: 25 monsters per request, with `claude-sonnet-5-5` (set `'env_model'` in the `'ai'` block to change it),
about $2–4 for ~2,000 monsters. Each batch is logged in `ai_usage` as kind `env` and doesn't count toward anyone's
daily reads.

## Reading stat blocks with Claude (optional)

People can have Claude copy a monster from a web page, a PDF, a screenshot or pasted text into the custom
monster form, or design a new one from a description ("a swamp hag on a giant turtle, CR 5"). It uses
**your** Anthropic API key, so nobody else needs an AI account. Designing a monster counts as one read.

1. Get an API key at https://platform.claude.com (Settings → API keys) and add some credit.
2. In `server/`, install the Anthropic SDK (again after any `git pull` that changes `composer.lock`):

   ```
   composer install --no-dev
   ```

   No `composer` on the host? `curl -sS https://getcomposer.org/installer | php`, then `php composer.phar install --no-dev`.
3. Add the key to `server/config.php`:

   ```php
   'ai' => [
       'anthropic_key' => 'sk-ant-…',
       'daily_limit'   => 20,   // reads per member per day (admins have no limit); optional
       'model'         => 'claude-opus-5-5', // optional
   ],
   ```

**AI-drawn monster art (optional).** Add your OpenAI key too, and everyone's **+ Add art → Generate with AI**
uses it, so they don't need an OpenAI account of their own:

```php
'ai' => [
    'anthropic_key'        => 'sk-ant-…',
    'openai_key'           => 'sk-…',      // from platform.openai.com/api-keys
    'image_daily_limit'    => 10,          // pictures per member per day (admins have no limit); optional
    'image_member_quality' => 'medium',    // the best quality members can pick: low (~1¢), medium (~5¢), high (~20¢)
],
```

The newest `gpt-image` model the key can use is picked automatically (set `'image_model'` to choose one).
Generated art still goes through approval like any other.

Each read is logged in the `ai_usage` table (who, what, tokens). A screenshot of one stat block costs a few
cents; a PDF costs more per page. `public/.user.ini` raises PHP's upload limit to 40 MB for PDFs.

## Load and update the 5e Artisanal Database

On your own computer, with the release's zip (or an unzipped folder):

```
php server/bin/adb-import.php ~/Downloads/5e_artisanal_database.zip --server=https://library.example.com --key=eml_…
```

That only shows what would change. Add `--apply` to send it. Monsters and spells are matched by their path
in the database: new ones are added, changed ones are updated (the old version is kept in history), and ones
that left the database are retired, never deleted. Custom monsters made in the library are never touched.
Use `--no-custom` when reading your own working copy, whose `custom` folders hold your homebrew.

## Try it locally

```
LIBRARY_DATA_DIR=/tmp/library php server/bin/user.php add "Me" --admin
LIBRARY_DATA_DIR=/tmp/library php -S 127.0.0.1:8790 -t server/public server/public/index.php
```

API: see the top of `public/index.php`.
