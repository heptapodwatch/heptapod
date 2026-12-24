# Public demo

The demo is a recording of the real app with the fictional agency's data. It needs no server and no database: a browser opens every page of a seeded development stack, the answers are saved as files, and a small Cloudflare Worker serves them.

```bash
demo/build.sh                 # seed the local stack, record every language, check the result
npm --prefix demo run dev     # look at it on http://127.0.0.1:8787
npm --prefix demo run deploy  # publish it
```

`build.sh` resets the local stack's database, like `scripts/dev-up.sh`. The `Public demo` workflow runs the same steps after each release.

## New features

There is no list of pages. The recorder starts at Status, follows every link and presses every button once, so a new page, tab, range or filter is recorded without a change here. Two things need a hand:

- **Data:** a feature looks empty until the agency scenario has data for it. Add it to `database/seeders/AgencyDemoSeeder.php`, or to `PublicDemoSeeder.php` when only the demo needs it.
- **Combinations:** one filter or sort away from the plain page is recorded, two together are not. The visitor then sees the plain page and a note.

`check.mjs` opens the finished demo and fails when a page has no answer, throws an error or contains an address of the recording machine.

## How it stays current between releases

- Dates move by whole days, so the recording always ends today.
- The recorded minute is the visitor's "now". It runs for one minute per page and then stops, or every check would soon look overdue.
- Nothing is saved. The app shows the refusal like any other, and an open form keeps what was typed. The language switch works, because each language is a recording of its own.
