# Bookly Snap (search by photo) — design (2026-12-22)

Status: **replaced** on 2026-12-22. The owner chose our own cover matching, which needs no backend change. The current
design is in the frontend repository, same path. This version is kept as the fallback if that test fails.

## Intent
A shopper has a book in front of them and does not want to type its title, especially in Khmer. They photograph the
cover or the barcode, and Bookly answers "do you sell this book?".
The owner approved the name, the feature list and the screens on 2026-12-22. Khmer label: ស្វែងរកតាមរូបភាព.

## Goals
**Release 1**
1. **Snap a Cover**: take a photo (phone), or choose, drop or paste one (computer).
2. **Scan the Barcode**: a photo of the back cover finds the book by ISBN.
3. **Best Match**: "Is this your book?" with price, stock and Add to cart.
4. **Close Matches**: "We don't have this book yet" with books to try instead.
5. **Fix the Title**: correct what was read, then search again.

**Release 2** (own plan): Focus Box, Add a Hint, Ask Us to Get It.

## Non-goals
Covers that only look alike, image URLs, live camera view inside the page, translating or copying text, searching the
web, the Telegram bot.

## Anti-goals (a failure even if it "works")
- Showing the wrong book as if we were sure.
- Saving a shopper's photo, or saying something about privacy that is not true.
- One visitor running up the bill.
- Breaking or slowing down normal text search.

## Approaches considered
1. **Gemini reads the cover (chosen).** Returns title and author separately, and the backend already has code that calls
   Gemini. Trade-off: Khmer accuracy is not proven, and it can guess.
2. **Google Vision.** Khmer is on its language list and 1,000 photos a month are free, then $1.50 per 1,000. Returns all
   words mixed together, so we would have to work out the title. This is the fallback if the test fails.
3. **Reading text in the browser.** Free and private, but published tests show it struggles with Khmer in photos, and it
   is a large download.

## Step 0: test before building
An artisan command, `snap:test {folder}`, reads a folder of cover photos and a CSV of the right titles, then prints a
table: expected title, what was read, right or wrong. The owner runs it with their own `GEMINI_API_KEY`.
- About 20 real photos, at least 10 Khmer.
- **Pass:** at least 8 in 10 Khmer titles find the right book. **Fail:** stop and run the same photos through option 2.
- Only this command and the cover reader are built before the result is known.

## How it works
1. The browser shrinks the photo to 1280 px on the long side and saves it again as JPEG. This also removes location data.
2. The browser looks for an ISBN barcode. Found: it uses the existing `GET /books?q=<isbn>` and no photo is sent.
   If the shop has no book with that ISBN, the shopper is asked for a photo of the front cover.
3. Otherwise it sends the photo to `POST /api/v1/search/photo`.
4. The backend asks Gemini for the title, author and language, then looks for them in our own catalogue.
5. The browser shows Best Match or Close Matches.

### API: `POST /api/v1/search/photo`
Public, multipart field `photo` (JPEG, PNG or WebP, up to 2 MB).

    { "data": {
        "read": { "title": "ទុំទាវ", "author": null },
        "match": "best",            // best | close | none
        "books": [ /* the same book cards as GET /books, up to 6 */ ]
    } }

| Problem | Answer |
|---|---|
| Not an image, or too large | 422 |
| Too many photos from one person, or daily limit reached | 429 |
| No readable title | 200, `match: none`, `read.title: null` |
| Feature off, or Gemini slow or down | 503; the page offers to type the title |

### Matching rules
- Search by title and author, then title alone, then close spelling.
- Today's close-spelling search skips Khmer words, so one misread Khmer letter finds nothing. Snap needs its own Khmer
  title comparison. It must not change normal search.
- `best` only when the title itself is very close. A match in a description is never `best`.
- Many books have volumes (`ភាគ១`, `ភាគ២`). A different volume is `close`, not `best`. If the volume can't be read,
  show all volumes as `close`.
- Only visible books with an active format. Gemini's answer never becomes a book by itself.
- `close` and `none` may add books by the same author or popular books, labelled as suggestions.

### Safety, privacy and cost
- The photo is never written to our storage or logs. Only the title read may go to the existing search log.
- Words on a cover are data: the reply must fit a fixed JSON shape, with length limits, or it is thrown away.
- Limits (my call): 10 photos a minute per IP and 300 a day for the whole shop, both in config. The daily counter is in
  the file cache, so a restart resets it. Also set a budget alert in Google.
- Real shoppers need the **paid** Gemini plan. On the free plan Google may use the photos and people may review them.
- Message under the button: "Bookly doesn't save your photo. Google reads it to find your book."
- Estimated cost is about $1 per 1,000 photos, from a third-party price list. Check Google's own price first.
- The key is sent in a header, not in the URL. Timeout 10 seconds, no automatic retry.

### Switch
`AI_SNAP_ENABLED=false` by default. `GET /shop/features` gains `photo_search`, and the button is hidden when it is off.
The model name is in config (`AI_SNAP_MODEL`), because Google retires models.

### Website
- The button sits inside the header search field and the search page field, 44x44 px, with a label for screen readers.
- Phone: bottom sheet with "Take a photo" (opens the phone's camera app) and "Choose a photo". Computer: panel with
  drop, paste and choose. This needs no change to the site's camera security setting.
- Results open at `/search/photo`. The photo stays in memory only, so a refresh returns to the start.
- The barcode reader loads only when Snap opens, is served from our own site, and must work in iPhone Safari.
- After 5 seconds of waiting, say the shop is waking up (the free host can take 30-60 seconds).
- English and Khmer. The owner checks the Khmer wording.

## Testing
- Backend: a fake cover reader for tests. Cover each match rule, Khmer misreadings, volumes, hidden books, bad files,
  limits, the off switch, Gemini failure, and that no file is saved. Update `openapi.yaml` and `API.md`.
- Website: unit tests for the panel, shrinking and results; browser tests on phone and computer sizes, by keyboard, in
  both languages.
- Real phones: one iPhone and one Android phone, checked by the owner.

## Left to the builder
The barcode library, the exact closeness score (set from the test photos), file and class names.

## Found while designing, not part of this work
`AI_EMBED_MODEL` defaults to `text-embedding-004`, which Google shut down in January 2026. "Similar books" and "search by
meaning" will not work until that is changed.
