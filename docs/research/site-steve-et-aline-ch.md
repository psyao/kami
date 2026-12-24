# steve-et-aline.ch on Velox: anonymous summary

What the site needs from a CMS: its types, its volumes and its needs. It describes the site as it ran locally on Velox on 2026-10-25, while WordPress served the public. What M13 builds from it is in [#770](https://github.com/psyao/kami/issues/770).

This repository is public and the site is a family's. The full research note, with its names and its references to the code, is in the site's private repository (`docs/wordpress-inventory.md`, appendix). No title, picture, person or address of the site is named here.

## Versions

PHP 8.3 or later, Laravel 13, Filament 5, Velox 1.1.0, MariaDB 10.11. The front is Blade, Tailwind 4, native ES modules and PhotoSwipe 5.4.4, built with Vite. The site has one language and shows its dates in Zurich's time zone.

## Content types and fields

| Type | Prefix | Hierarchical | Ordered by hand | Archive | Fields |
| --- | --- | --- | --- | --- | --- |
| Page | none | yes | yes | no | Rich text body, with the Gallery Block |
| Post | `articles` | no | no | yes, with a Feed | Rich text body, with the Gallery and `Video` Blocks; Categories and Tags |
| Gallery | `photos` | yes | yes | no | `photos` (ordered images), `cover` (one image), `description` |

- An album is a Gallery that holds Galleries and no picture of its own.
- A Gallery's cover is its Social image, and its description its Meta description.
- Category and Tag are public Taxonomies, several Terms to a Post, both optional.
- The Home is a Page whose `render()` lists the 5 latest Posts.
- The Gallery Block holds one required link to a Gallery. It is used 5 times.

| Content | Count |
| --- | ---: |
| Posts | 10 |
| Pages, the Home included | 5 |
| Galleries | 14, of which 4 albums |
| Pictures | 1,105 |
| Media Folders | 15 |
| Categories, Tags | 4, 31 |
| Menu Items | 5 in `primary`, 1 in `footer` |
| Redirects | 1,186 |

## Authors

WordPress has two users. Velox's import gave the second one an account with the Writer Role, no password and no e-mail sent. The public site shows no author anywhere.

## Galleries

- 10 galleries in 4 albums: one of 718 pictures, one of 126, the others of 4 to 70.
- NextGEN's order, covers, slugs and descriptions are kept. The publication date is the earliest real capture date, read in Swiss time; most pictures of the largest gallery have none.
- Pictures are filed in folders by album, then gallery.
- No picture caption is imported or shown. The alt text describes the picture for 20 of them; elsewhere it repeats a file or gallery name, so it is dropped and each link is named after its gallery and its number.

### Conversions

- Velox makes WebP variants (Kami's Conversions) of up to five widths at upload, never wider than the original, and keeps the originals private.
- The tiles are cropped by the stylesheet, so the site widens `sizes` itself for pictures broader than their tile (`<x-photo>`).

### The viewer

- PhotoSwipe loads only on a page that shows a grid. Without JavaScript, a link opens the picture.
- Tab order, grid order and viewer order are the same. A link past the grid precedes each one.
- PhotoSwipe's controls and announcements are put into French by the site.

### Performance

| Measure | Value |
| --- | --- |
| Originals | 1,105 files, 720 MB |
| Variants | 3,816 files, 324 MB |
| Upload of all pictures | 464 to 494 s; median 0.10 s and p95 1.3 s per picture; 113 MB peak |
| Whole import, pictures included, in a separate run | 466 s, 133 MB peak |
| Media Library and picker at 1,105 items | 0.3 to 0.7 s |

The largest gallery shows its 718 pictures on one page. The first 5 load at once, the others as the visitor reaches them.

## URL structure

### Public routes

- The Home, Pages at the root, `/articles` and its Posts, `/category/<slug>`, `/tag/<slug>`, `/photos/<album>/<gallery>`, `/feed`, `/sitemap.xml`.
- `/photos` is a Page. Galleries sit under it by their Prefix only, not as its children.
- A Velox Redirect targets an Entry or a Term only, so the site declares routes for the rest: WordPress's second page of Posts, Yoast's sitemaps and the other feed formats.

### Old WordPress URLs

Velox's test replays 1,233 former addresses, each one 301 to a 200. [#771](https://github.com/psyao/kami/issues/771) completed the list from the live site.

| Former address | Target |
| --- | --- |
| A Post at its slug or a former slug; a Category without its base | The Entry or Term |
| NextGEN's address of a gallery, of each of its pages, of each of its pictures | The Gallery |
| A picture opened from inside a Post | The Post |
| NextGEN's picture tags | The Gallery that holds the pictures |
| `?feed=` with `rdf`, `rss`, `rss2` or `atom` | The Feed |
| NextGEN's address of a gallery by query string | The photos Page, not the Gallery |
| Any other `?feed=`, `?p=`, `?page_id=`, `?m=`, `?author=`, `?s=` and the like | 404 on Velox |

## The WordPress and NextGEN import

### Transformations

- Bodies: gallery and album shortcodes as Gallery Blocks, then WordPress's paragraph rules (`wpautop()`), `h4` as `h3`, empty paragraphs dropped, then Velox's HTML conversion.
- Links to the site's own pages become paths, those that reach a gallery by query string included. An unknown target stops the import.
- Dates come from WordPress's UTC columns. Yoast's descriptions are kept, its titles dropped.

### Idempotency

None. The import refuses to run once any Entry or Media Item exists. It writes everything in one transaction that ends with a count check. Files escape that transaction, so each run first clears the media folders.

### Legacy IDs

None is kept. WordPress's and NextGEN's ids live in memory during the run; the Redirects are the only trace of former addresses.

### Known losses

- Drafts, comments, and author and date archives.
- Two dead images with their captions, and one of two featured images.
- Three albums that no page shows.
- NextGEN's alt texts, but for 20.
- Search and the sidebar.

## Design and accessibility

- An editorial layout made for the site, checked for WCAG AA contrast, with a visible focus ring everywhere, the viewer included.
- A skip link to the content, a menu button of 44 px on a phone, the current section marked.
- Movement is CSS only, and off when the visitor's system asks for it.
- Fonts are downloaded at build time: no page asks a third party for anything.
- The site's own ADR rejects Livewire, Alpine and Inertia for the public site.
- Pictures show as a mosaic: 6 columns on a wide screen, 2 on a phone.

## Work-arounds for Velox

| What the site does itself | What was missing |
| --- | --- |
| Copies WordPress's paragraph rules | HTML conversion that reads WordPress's line breaks |
| Holds the whole importer | An import that replays, and a source for WordPress and NextGEN |
| Lists the latest Posts and answers old query strings in the Home's `render()` | A Home that lists content, and Redirects on a query string |
| Declares routes for former addresses that no Entry held | Redirects to any path |
| Marks the menu's current section by path | A Menu that marks the ancestors of the current page |
| Widens `sizes` for cropped tiles | Variants that know their crop |
| Writes its own teaser | A Summary that leaves Blocks out |
| Sets the database session to UTC | A documented time zone for MariaDB |

## Tests

Nine test files, run locally on the real dump and never in CI: content, order, bodies, links, former addresses, layout, galleries, viewer, and an admin save after which every value reads the same.
