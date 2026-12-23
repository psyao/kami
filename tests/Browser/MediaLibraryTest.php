<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

/**
 * Nests the `files[]` part of Livewire's upload request, as PHP does.
 *
 * ponytail: pest-plugin-browser's server keeps a multipart name such as `files[]` flat, so Livewire would see no file;
 * V1 at the latest, sooner once the plugin nests them as PHP does.
 */
final class NestUploadedFiles
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->files->has('files[]')) {
            $request->files->set('files', [$request->files->get('files[]')]);
            $request->files->remove('files[]');
        }

        return $next($request);
    }
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    // Where Livewire keeps temporary uploads while the application runs its tests.
    Storage::fake('tmp-for-tests');
    app(Kernel::class)->prependMiddleware(NestUploadedFiles::class);
});

/**
 * Drops these files, SVGs unless named otherwise, on the upload field, as an editor dragging them from their desktop does: one `drop` holding every file.
 *
 * ponytail: text files only, V1 at the latest: pest-plugin-browser's server garbles a binary multipart body (a JPEG reaches
 * Livewire as `application/octet-stream`); the `Kami` suite uploads photos and PDFs. Binary fixtures once the plugin keeps bytes.
 *
 * @param  array<string, string>  $files  Content by filename.
 */
function dropFiles(array $files): string
{
    $list = implode(',', array_map(fn (string $name, string $content): string => sprintf('new File([%s], %s, { type: %s })', json_encode($content), json_encode($name), json_encode(match (pathinfo($name, PATHINFO_EXTENSION)) {
        'pdf' => 'application/pdf',
        default => 'image/svg+xml',
    })), array_keys($files), $files));

    return <<<JS
        const transfer = new DataTransfer();
        [{$list}].forEach((file) => transfer.items.add(file));
        const target = document.querySelector('.filepond--drop-label');
        // FilePond takes a drop only within its area: the pointer at its centre.
        const area = target.getBoundingClientRect();
        // `view`, or the event's page position leaves out how far the page is scrolled.
        const at = { view: window, clientX: area.x + area.width / 2, clientY: area.y + area.height / 2 };
        for (const type of ['dragenter', 'dragover', 'drop']) {
            target.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer: transfer, ...at }));
        }
        JS;
}

it('takes several files dragged onto the library at once', function () {
    $page = assertAxeClean(signIn()
        ->navigate('/admin/media')
        ->click('internal:role=button[name="Upload"s]')
        ->assertSee('Up to 20 files')
        // FilePond loads after the modal (`x-load`): its drop area replaces the plain input.
        ->assertPresent('.filepond--drop-label'), admin: true);

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
    $page->script(dropFiles(['Logo.svg' => $svg, 'Icon.svg' => $svg]));

    assertAxeClean($page->assertSee('Icon.svg')
        ->press('internal:role=dialog >> internal:role=button[name="Upload"s]')
        ->assertSee('2 files uploaded.')
        ->assertSee('logo')
        ->assertSee('Missing'), admin: true)
        ->assertNoJavaScriptErrors();

    expect(Media::query()->count())->toBe(2);

    // Under reduced motion, as `signIn()`: axe never measures the modal mid-fade.
    foreach ([visit('/admin/media', ['reducedMotion' => 'reduce'])->inDarkMode(), visit('/admin/media', ['reducedMotion' => 'reduce'])->on()->mobile()] as $page) {
        assertAxeClean($page->assertSee('logo'), admin: true);
        assertAxeClean($page
            ->click('internal:role=button[name="Upload"s]')
            ->assertPresent('.filepond--drop-label'), admin: true)
            ->assertNoJavaScriptErrors();
    }
});

it('previews an SVG no taller than a raster in the upload modal', function () {
    // Once the modal is still: FilePond ignores a drop beside its area.
    $page = idle(signIn()->navigate('/admin/media')
        ->click('internal:role=button[name="Upload"s]')
        ->assertPresent('.filepond--drop-label'));

    // A small raster, drawn here as no binary file goes through `dropFiles()`, beside an SVG with no size of its own.
    $page->script(<<<'JS'
        async () => {
            const canvas = Object.assign(document.createElement('canvas'), { width: 60, height: 40 });
            canvas.getContext('2d').fillRect(0, 0, 60, 40);
            const raster = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
            const svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24"/></svg>';
            const pond = document.querySelector('.fi-fo-file-upload');
            const transfer = new DataTransfer();
            transfer.items.add(new File([raster], 'Photo.png', { type: 'image/png' }));
            transfer.items.add(new File([svg], 'Logo.svg', { type: 'image/svg+xml' }));
            const target = pond.querySelector('.filepond--drop-label');
            const area = target.getBoundingClientRect();
            const at = { view: window, clientX: area.x + area.width / 2, clientY: area.y + area.height / 2 };
            for (const type of ['dragenter', 'dragover', 'drop']) {
                target.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer: transfer, ...at }));
            }
        }
        JS);
    assertBecomes($page, "JSON.stringify([...document.querySelectorAll('.filepond--image-preview-wrapper')].map((preview) => Math.round(preview.getBoundingClientRect().height)))", '[96,96]');

    assertAxeClean(idle($page), admin: true)->assertNoJavaScriptErrors();
});

it('refuses another type in a sentence, before any upload, in Replace file and in a picker', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami']);
    $page = signIn();

    foreach ([
        ["/admin/media/{$media->id}/edit", 'Replace file', 'Only another image can replace this one.'],
        ["/admin/projects/{$entry->id}/edit", 'Upload a file for Cover image', 'This field takes images only.'],
    ] as [$url, $button, $sentence]) {
        idle($page->navigate($url)
            ->click("internal:role=button[name=\"{$button}\"s]")
            ->assertPresent('.filepond--drop-label'))
            ->script(dropFiles(['Brochure.pdf' => '%PDF-1.4']));
        assertAxeClean(idle($page->assertSeeIn('.filepond--file-status', $sentence)->assertDontSee('Expects')), admin: true)
            ->assertNoJavaScriptErrors();
    }
});

it('takes several files dragged onto a multiple Media Field, after those it holds', function () {
    $held = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'gallery' => [$held->id]]);

    $page = assertAxeClean(idle(signIn()->navigate("/admin/projects/{$entry->id}/edit")
        ->click('internal:role=button[name="Upload: Gallery"s]')
        ->assertPresent('.filepond--drop-label')), admin: true);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
    $page->script(dropFiles(['Logo.svg' => $svg, 'Icon.svg' => $svg]));

    assertAxeClean(idle($page->assertSee('Icon.svg')), admin: true)
        ->press('internal:role=dialog >> internal:role=button[name="Upload"s]')
        ->assertSee('2 files uploaded.')
        ->assertPresent('internal:role=button[name="Remove icon"s]')
        ->press('Save changes')
        ->assertSee('Saved')
        ->assertNoJavaScriptErrors();

    expect(Entry::query()->withUnpublished()->with('gallery')->findOrFail($entry->id)->gallery->pluck('name')->all())->toHaveCount(3)->toContain('logo', 'icon')
        ->and(Entry::query()->withUnpublished()->with('gallery')->findOrFail($entry->id)->gallery->first()?->id)->toBe($held->id);
});

it('edits a Media item\'s alt text in each Locale, asking for it in the default one, and lists the Entries using it', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));
    resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'cover' => $media->id]);
    resolve(TrashEntry::class)->handle(resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Velox', 'gallery' => [$media->id]]));

    $page = assertAxeClean(signIn()
        ->navigate('/admin/media')
        ->click('pixel')
        ->assertSee('Replace file')
        ->assertSee('Velox (in the Trash)')
        ->assertPresent('internal:role=link[name="Kami"s]'), admin: true);
    assertAxeClean($page
        ->assertAttribute('[id="form.alt"]', 'required', 'required')
        ->fill('[id="form.alt"]', 'Un pixel')
        ->press('internal:role=button[name="Save changes"s]')
        ->assertSee('Saved')
        ->press('internal:role=button[name="FR"s]')
        ->click('internal:role=menuitem[name="EN"s]')
        ->assertSee('Translation: EN'), admin: true);
    assertAxeClean($page
        ->click('internal:role=button[name="Replace file"s]')
        ->assertPresent('.filepond--drop-label'), admin: true)
        ->assertNoJavaScriptErrors();

    expect(Media::query()->sole()->alt())->toBe('Un pixel');

    foreach ([visit("/admin/media/{$media->id}/edit", ['reducedMotion' => 'reduce'])->inDarkMode(), visit("/admin/media/{$media->id}/edit/en", ['reducedMotion' => 'reduce'])->on()->mobile()] as $page) {
        assertAxeClean($page->assertSee('Alt text'), admin: true)->assertNoJavaScriptErrors();
    }
});

it('browses, creates, renames, moves and deletes folders and files Media in them, with the keyboard alone', function () {
    $folders = resolve(SaveMediaFolder::class);
    $events = $folders->handle(['name' => 'Events']);
    $folders->handle(['name' => 'Spring', 'parent' => $events->id]);
    $pixel = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $events->id]);

    $page = assertAxeClean(idle(signIn()->navigate('/admin/media')->assertSee('pixel')), admin: true)
        ->keys('internal:role=navigation[name="Folders"s] >> internal:role=link[name="Events"s]', 'Enter')
        ->assertPresent('internal:role=heading[name="Events"s]')
        ->assertPresent('internal:role=navigation[name="Folders"s] >> internal:role=link[name="Spring"s]');
    assertAxeClean(idle($page), admin: true);

    assertAxeClean(idle($page
        ->keys('internal:role=button[name="New folder"s]', 'Enter')
        ->assertPresent('internal:role=dialog >> internal:role=textbox')), admin: true)
        ->fill('internal:role=dialog >> internal:role=textbox', 'Autumn')
        ->keys('internal:role=dialog >> internal:role=textbox', 'Enter')
        ->assertSee('Folder created')
        ->assertPresent('internal:role=link[name="Autumn"s]');

    // Named after the item, not its id (`kami.js`).
    assertAxeClean(idle(idle($page)
        ->keys('.fi-ta-record-checkbox[aria-label*="pixel"]', 'Space')
        ->keys('internal:role=button[name="Move to a folder"s]', 'Enter')
        ->assertPresent('internal:role=dialog >> .fi-select-input-btn')), admin: true)
        ->keys('internal:role=dialog >> .fi-select-input-btn', 'Enter')
        ->fill('internal:role=dialog >> .fi-select-input-search-ctn input', 'Autumn')
        ->assertPresent('internal:role=option[name="Events / Autumn"s]')
        ->assertMissing('internal:role=option[name="Events / Spring"s]')
        ->keys('internal:role=dialog >> .fi-select-input-search-ctn input', ['ArrowDown', 'Enter'])
        ->keys('internal:role=dialog >> internal:role=button[name="Move"s]', 'Enter')
        ->assertSee('1 item moved.');

    expect($pixel->fresh()?->folder_id)->toBe(MediaFolder::query()->where('name', 'Autumn')->sole()->id);

    // The menu of the open folder: rename, move, delete.
    assertAxeClean(idle(idle($page)
        ->keys('internal:role=button[name="Folder actions"s]', 'Enter')
        ->assertPresent('internal:role=menuitem[name="Rename folder"s]')), admin: true)
        ->keys('internal:role=menuitem[name="Rename folder"s]', 'Enter')
        ->fill('internal:role=dialog >> internal:role=textbox', 'Festivals')
        ->keys('internal:role=dialog >> internal:role=textbox', 'Enter')
        ->assertPresent('internal:role=heading[name="Festivals"s]');

    idle($page)
        ->keys('internal:role=link[name="Autumn"s]', 'Enter')
        ->assertPresent('internal:role=heading[name="Autumn"s]');
    assertAxeClean(idle(idle($page)
        ->keys('internal:role=button[name="Folder actions"s]', 'Enter')
        ->keys('internal:role=menuitem[name="Move folder"s]', 'Enter')
        ->assertPresent('internal:role=dialog >> .fi-select-input-btn')), admin: true)
        ->keys('internal:role=dialog >> .fi-select-input-btn', 'Enter')
        ->fill('internal:role=dialog >> .fi-select-input-search-ctn input', 'Top')
        ->assertPresent('internal:role=option[name="Top level"s]')
        ->keys('internal:role=dialog >> .fi-select-input-search-ctn input', ['ArrowDown', 'Enter'])
        ->keys('internal:role=dialog >> internal:role=button[name="Move"s]', 'Enter')
        ->assertSee('Folder moved');
    expect(MediaFolder::query()->where('name', 'Autumn')->sole()->parent_id)->toBeNull();

    // Emptied from the item's own page, the folder can go.
    assertAxeClean($page->navigate("/admin/media/{$pixel->id}/edit")->assertPresent('.fi-select-input-value-remove-btn'), admin: true)
        ->fill('[id="form.alt"]', 'A pixel')
        ->keys('.fi-select-input-btn', 'Enter')
        ->fill('.fi-select-input-search-ctn input', 'Spring')
        ->assertPresent('internal:role=option[name="Festivals / Spring"s]')
        ->keys('.fi-select-input-search-ctn input', ['ArrowDown', 'Enter'])
        ->keys('internal:role=button[name="Save changes"s]', 'Enter')
        ->assertSee('Saved');
    expect($pixel->fresh()?->folder?->name)->toBe('Spring');

    $autumn = MediaFolder::query()->where('name', 'Autumn')->sole();
    assertAxeClean(idle(idle($page->navigate("/admin/media?folder={$autumn->id}")->assertPresent('internal:role=heading[name="Autumn"s]'))
        ->keys('internal:role=button[name="Folder actions"s]', 'Enter')
        ->keys('internal:role=menuitem[name="Delete folder"s]', 'Enter')
        ->assertSee('Only an empty folder can be deleted.')), admin: true)
        ->keys('internal:role=alertdialog >> internal:role=button[name="Confirm"s]', 'Enter')
        ->assertSee('Folder deleted')
        ->assertPresent('internal:role=heading[name="Media"s]')
        ->assertNoJavaScriptErrors();

    foreach ([visit("/admin/media?folder={$events->id}", ['reducedMotion' => 'reduce'])->inDarkMode(), visit("/admin/media?folder={$events->id}", ['reducedMotion' => 'reduce'])->on()->mobile()] as $page) {
        // The path stays on a phone, where Filament hides breadcrumbs (`kami.css`).
        assertAxeClean(idle($page)->assertSee('Spring')->assertVisible('internal:role=navigation[name="Breadcrumb"s] >> internal:role=link[name="Media"s]'), admin: true)->assertNoJavaScriptErrors();
    }
});
