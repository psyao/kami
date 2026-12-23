<?php

declare(strict_types=1);

use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Psyao\Kami\Admin\Internal\MediaResource;
use Psyao\Kami\Admin\Internal\MediaResource\EditMedia;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Actions\TrashEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Psyao\Kami\Media\Actions\SaveMediaFolder;
use Psyao\Kami\Media\Media;
use Psyao\Kami\Media\MediaFolder;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    config(['kami.sites.default.locales' => ['en', 'fr']]);
});

/** A Media item's edit page in a Locale, for a User holding the Role, or these Permissions under a Role of their own. */
function mediaPage(Media $media, ?string $locale = null, string | array $role = 'administrator'): Testable
{
    signInWith($role);
    Filament::setCurrentPanel('admin');

    return Livewire::test(EditMedia::class, ['record' => $media->id, ...$locale === null ? [] : ['locale' => $locale]]);
}

it('saves alt text and caption in the Locale edited, and credit and decorative for every Locale', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'A beach', 'caption' => 'Our holidays']);

    mediaPage($media, 'fr', ['kami.media.view', 'kami.media.update'])
        // A value of the default Locale is not this one's: saved, it would become its own.
        ->assertSchemaStateSet(['alt' => null, 'caption' => null, 'credit' => null, 'decorative' => false])
        ->fillForm(['alt' => 'Une plage', 'credit' => 'Ada'])
        ->call('save')
        ->assertHasNoFormErrors();

    $media = Media::query()->findOrFail($media->id);
    $alt = fn (string $locale): ?string => $media->translations->firstWhere('locale', $locale)?->alt;

    expect([$alt('en'), $alt('fr'), $media->credit, $media->caption()])->toBe(['A beach', 'Une plage', 'Ada', 'Our holidays']);

    mediaPage($media)->assertSchemaStateSet(['alt' => 'A beach', 'caption' => 'Our holidays', 'credit' => 'Ada']);
});

it('requires alt text in the default Locale unless the image is decorative', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));

    mediaPage($media)->fillForm(['alt' => ''])->call('save')->assertHasFormErrors(['alt' => 'required']);
    mediaPage($media)->fillForm(['alt' => '', 'decorative' => true])->call('save')->assertHasNoFormErrors();
    mediaPage($media, 'fr')->fillForm(['alt' => '', 'decorative' => false, 'caption' => 'Un pixel'])->call('save')->assertHasNoFormErrors();

    expect(Media::query()->findOrFail($media->id)->isDecorative())->toBeFalse();
});

it('asks no alt text of a document', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/brochure.pdf'));

    mediaPage($media)
        ->assertFormFieldHidden('alt')
        ->assertFormFieldHidden('decorative')
        ->fillForm(['caption' => 'Our brochure'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Media::query()->findOrFail($media->id)->caption())->toBe('Our brochure');
});

it('replaces the file within its family, generating the thumbnail after the response', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'));

    mediaPage($media, role: ['kami.media.view', 'kami.media.update'])
        ->callAction('replace', ['file' => uploadedFixture('pixel.png')])
        ->assertHasNoActionErrors()
        ->assertNotified('File replaced');

    $replaced = Media::query()->findOrFail($media->id);

    expect($replaced->checksum)->toBe(hash_file('sha256', fixture('media/pixel.png')));

    app(DeferredCallbackCollection::class)->invoke();

    expect(Storage::disk('public')->exists(MediaResource::thumbnail($replaced)->path()))->toBeTrue();
});

it('says that an animated replacement will be shown still', function () {
    mediaPage(resolve(SaveMedia::class)->handle(fixture('media/pixel.png')))
        ->callAction('replace', ['file' => uploadedFixture('animated.gif')])
        ->assertNotified(Notification::make()->warning()->persistent()->title('1 animated image will be shown still')
            ->body('Visitors will only see the first frame.<ul><li><strong>animated.gif</strong></li></ul>'));
});

it('shows the item\'s folder by its path and changes it, taking it out too, in any Locale', function () {
    $folders = resolve(SaveMediaFolder::class);
    $events = $folders->handle(['name' => 'Events']);
    $spring = $folders->handle(['name' => 'Spring', 'parent' => $events->id]);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['alt' => 'A pixel', 'folder' => $events->id]);
    $page = fn (?string $locale = null): Testable => mediaPage($media, $locale, ['kami.media.view', 'kami.media.update']);

    $page()
        ->assertSchemaStateSet(['folder' => $events->id])
        ->assertFormFieldExists('folder', fn (Select $field): bool => $field->getOptionsLimit() === 1000 && $field->getOptions() === [$events->id => 'Events', $spring->id => 'Events / Spring'])
        ->fillForm(['folder' => $spring->id])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($media->fresh()?->folder_id)->toBe($spring->id);

    $page('fr')->fillForm(['folder' => null])->call('save')->assertHasNoFormErrors();
    expect($media->fresh()?->folder_id)->toBeNull();

    $page()->fillForm(['folder' => '01jd0000000000000000000000'])->call('save')->assertHasFormErrors(['folder']);
});

it('shows on its field a folder deleted by another request during the save, storing nothing', function () {
    $spring = resolve(SaveMediaFolder::class)->handle(['name' => 'Spring']);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['alt' => 'A pixel']);
    $page = mediaPage($media)->fillForm(['folder' => $spring->id, 'credit' => 'Ada']);
    onceAfterQuery('/^select .id. from .kami_media_folders/', fn () => DB::table('kami_media_folders')->where('id', $spring->id)->delete());

    $page->call('save')
        ->assertHasFormErrors(['folder'])
        ->assertSee('This folder does not exist in this Site.')
        ->assertNotNotified();
    expect($media->fresh())->folder_id->toBeNull()->credit->toBeNull();
});

it('leaves the folder alone when the editor did not change it, moved meanwhile or not', function () {
    [$events, $brand] = array_map(fn (string $name): MediaFolder => resolve(SaveMediaFolder::class)->handle(['name' => $name]), ['Events', 'Brand']);
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['folder' => $events->id]);
    $page = mediaPage($media);
    resolve(SaveMedia::class)->handle(null, ['folder' => $brand->id], $media);

    // The form then shows where the item is, and a change made from there is saved.
    $page->fillForm(['alt' => 'A pixel'])->call('save')->assertHasNoFormErrors()->assertSchemaStateSet(['folder' => $brand->id]);
    expect($media->fresh()?->folder_id)->toBe($brand->id);

    $page->fillForm(['folder' => $events->id])->call('save')->assertHasNoFormErrors();
    expect($media->fresh()?->folder_id)->toBe($events->id);
});

it('sets the Focal point from any Locale, generating the thumbnail after the response, and puts it back at the centre', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'A beach']);
    $page = fn (?string $locale = null): Testable => mediaPage($media, $locale, ['kami.media.view', 'kami.media.update']);

    $page()->assertSchemaStateSet(['focal' => ['x' => 0.5, 'y' => 0.5]])
        ->fillForm(['focal' => ['x' => 0.25, 'y' => 0.4]])->call('save')->assertHasNoFormErrors();
    $moved = $media->fresh();
    expect([$moved?->focal_x, $moved?->focal_y])->toBe([0.25, 0.4])
        ->and(MediaResource::thumbnail($moved)->url())->not->toBe(MediaResource::thumbnail($media)->url());

    $thumbnail = fn (): bool => Storage::disk('public')->exists(MediaResource::thumbnail($moved)->path());
    expect($thumbnail())->toBeFalse();
    app(DeferredCallbackCollection::class)->invoke();
    expect($thumbnail())->toBeTrue();

    $page('fr')->assertSchemaStateSet(['focal' => ['x' => 0.25, 'y' => 0.4]])
        ->fillForm(['focal' => ['x' => 0.5, 'y' => 0.5]])->call('save')->assertHasNoFormErrors();
    expect($media->fresh()?->focal_x)->toBeNull();
});

it('leaves the Focal point alone when the editor did not change it, moved meanwhile or not', function () {
    // On the edge: 0 and 1 come back from the browser as integers.
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['focal' => ['x' => 0, 'y' => 1]]);
    $page = mediaPage($media);
    resolve(SaveMedia::class)->handle(null, ['focal' => ['x' => 0.25, 'y' => 0.4]], $media);

    // The form then shows where the point is, and a change made from there is saved.
    $page->fillForm(['alt' => 'A beach'])->call('save')->assertHasNoFormErrors()->assertSchemaStateSet(['focal' => ['x' => 0.25, 'y' => 0.4]]);
    expect($media->fresh()?->focal_x)->toBe(0.25);
    // Nor is a thumbnail generated for it.
    app(DeferredCallbackCollection::class)->invoke();
    expect(Storage::disk('public')->exists(MediaResource::thumbnail($media->fresh())->path()))->toBeFalse();

    $page->fillForm(['focal' => ['x' => 0, 'y' => 1]])->call('save')->assertHasNoFormErrors();
    expect($media->fresh()?->focal_x)->toBe(0.0);
});

it('offers no Focal point on a document or an SVG', function (string $fixture) {
    $media = resolve(SaveMedia::class)->handle(fixture("media/{$fixture}"), ['alt' => 'A logo']);

    mediaPage($media)->assertFormFieldHidden('focal')->fillForm(['credit' => 'Ada'])->call('save')->assertHasNoFormErrors();

    expect($media->fresh()?->credit)->toBe('Ada');
})->with(['brochure.pdf', 'logo.svg']);

it('shows the Focal point as a replacement leaves it: kept at the same dimensions, chosen but not saved included, at the centre otherwise', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'A beach', 'focal' => ['x' => 0.25, 'y' => 0.4]]);
    $image = imagecreatetruecolor(64, 48);
    ob_start();
    imagepng($image);
    $retouched = UploadedFile::fake()->createWithContent('retouched.png', (string) ob_get_clean());

    mediaPage($media)
        ->callAction('replace', ['file' => $retouched])->assertHasNoActionErrors()
        ->assertSchemaStateSet(['focal' => ['x' => 0.25, 'y' => 0.4]])
        ->fillForm(['focal' => ['x' => 0.75, 'y' => 0.4]])
        ->callAction('replace', ['file' => uploadedFixture('Holiday Photo.JPG')])->assertHasNoActionErrors()
        ->assertSchemaStateSet(['focal' => ['x' => 0.75, 'y' => 0.4]])
        ->callAction('replace', ['file' => uploadedFixture('rotated-gps.jpg')])->assertHasNoActionErrors()
        ->assertSchemaStateSet(['focal' => ['x' => 0.5, 'y' => 0.5]])
        ->call('save')->assertHasNoFormErrors();

    expect($media->fresh()?->focal_x)->toBeNull();
});

it('leaves the folder alone when a replacement resets the Focal point, moved meanwhile or not', function () {
    [$events, $brand] = array_map(fn (string $name): MediaFolder => resolve(SaveMediaFolder::class)->handle(['name' => $name]), ['Events', 'Brand']);
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'), ['alt' => 'A beach', 'folder' => $events->id]);
    $page = mediaPage($media);
    resolve(SaveMedia::class)->handle(null, ['folder' => $brand->id], $media);

    $page->callAction('replace', ['file' => uploadedFixture('rotated-gps.jpg')])->assertHasNoActionErrors()
        ->call('save')->assertHasNoFormErrors();

    expect($media->fresh()?->folder_id)->toBe($brand->id);
});

it('refuses a replacement of another family on the file it was given', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/Holiday Photo.JPG'));

    mediaPage($media)
        ->callAction('replace', ['file' => uploadedFixture('brochure.pdf')])
        ->assertHasActionErrors(['file']);

    expect(Media::query()->findOrFail($media->id)->checksum)->toBe($media->checksum);
});

it('says in a sentence that only another image replaces one', function (string $locale, string $sentence) {
    app()->setLocale($locale);

    mediaPage(resolve(SaveMedia::class)->handle(fixture('media/pixel.png')))
        ->callAction('replace', ['file' => uploadedFixture('brochure.pdf')])
        ->assertHasActionErrors(['file' => $sentence]);
})->with([
    'English' => ['en', 'Only another image can replace this one.'],
    'French' => ['fr', 'Seule une autre image peut remplacer celle-ci.'],
]);

it('takes kami.media.update to edit', function () {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));

    mediaPage($media, role: ['kami.media.view'])->assertForbidden();
});

it('refuses a Locale the Site does not declare, and the default Locale\'s own segment', function (string $locale) {
    $media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'));

    mediaPage($media, $locale)->assertNotFound();
})->with(['de', 'en']);

describe('used by and delete', function () {
    beforeEach(function () {
        $this->media = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'), ['alt' => 'A pixel']);
    });

    /** Projects using the Media item: Kami as its cover, Velox in its gallery and in the Trash. */
    function usedByProjects(Media $media): Entry
    {
        resolve(TrashEntry::class)->handle(resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Velox', 'gallery' => [$media->id]], locale: 'en'));

        return resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'cover' => $media->id], locale: 'en');
    }

    it('lists the Entries using it, each linked to its edit page, those in the Trash marked and not linked', function () {
        $kami = usedByProjects($this->media);

        mediaPage($this->media)
            ->assertSeeHtml('href="' . url("admin/projects/{$kami->id}/edit") . '"')
            ->assertSee('Velox (in the Trash)')
            ->assertDontSeeHtml('>Velox (in the Trash)</a>');
    });

    it('counts, with no title and no link, the Entries of types the User may not view', function () {
        $kami = usedByProjects($this->media);

        mediaPage($this->media, role: ['kami.media.view', 'kami.media.update'])
            ->assertSee('2 restricted Entries')
            ->assertDontSeeHtml('<li>Kami</li>')
            ->assertDontSee('Velox')
            ->assertDontSeeHtml('/admin/projects/');

        // Velox of a type the Role does not grant `view` on, Kami of one it does.
        DB::table('kami_entries')->where('type', 'project')->whereNotNull('deleted_at')->update(['type' => 'retired']);
        mediaPage($this->media, role: ['kami.media.view', 'kami.media.update', 'kami.entries.project.view', 'kami.entries.project.update'])
            ->assertSeeHtml("/admin/projects/{$kami->id}/edit")
            ->assertSee('1 restricted Entry')
            ->assertDontSee('Velox');
    });

    // Its edit page would answer 403: named, as one in the Trash is (#667).
    it('names, with no link, an Entry the User may not edit', function (string $status, array $permissions) {
        $kami = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami', 'cover' => $this->media->id, 'status' => $status]);

        mediaPage($this->media, role: ['kami.media.view', 'kami.media.update', ...$permissions])
            ->assertSeeHtml('<li>Kami</li>')
            ->assertDontSeeHtml("/admin/projects/{$kami->id}/edit");
    })->with([
        'without update' => ['draft', ['kami.entries.project.view']],
        'published, without publish (ADR 0019)' => ['published', ['kami.entries.project.view', 'kami.entries.project.update']],
    ]);

    it('counts the Entries of a type no longer declared, whose Permissions nobody holds', function () {
        usedByProjects($this->media);

        // A type taken out of `kami.types`, its Entries left in the database.
        DB::table('kami_entries')->update(['type' => 'retired']);
        mediaPage($this->media)->assertSee('2 restricted Entries')->assertDontSee('Velox')->assertDontSeeHtml('/admin/projects/');
    });

    it('lists the first 50 Entries, then how many more', function () {
        foreach (range(1, 51) as $number) {
            resolve(SaveEntry::class)->handle(Project::class, ['title' => "Project {$number}", 'cover' => $this->media->id], locale: 'en');
        }

        mediaPage($this->media)->assertSee('Project 50')->assertDontSee('Project 51')->assertSee('and 1 more');

        app()->setLocale('fr');
        mediaPage($this->media)->assertSeeHtml('<li>et 1 autre</li>');
    });

    it('says when no Entry uses it', function () {
        mediaPage($this->media)->assertSee('No Entry uses it.');
    });

    it('refuses to delete a Media item in use on a notification naming the Entries', function () {
        usedByProjects($this->media);

        mediaPage($this->media)
            ->callAction(DeleteAction::class)
            ->assertNotified(Notification::make()->danger()->title('Entries use this item: Velox (in the Trash), Kami. Remove it from them, or delete those in the Trash for good, first.'));

        expect(Media::query()->find($this->media->id))->not->toBeNull();
    });

    it('deletes an unused Media item, back to the library', function () {
        mediaPage($this->media, role: ['kami.media.view', 'kami.media.update', 'kami.media.delete'])
            ->callAction(DeleteAction::class)
            ->assertRedirect(MediaResource::getUrl('index'));

        expect(Media::query()->find($this->media->id))->toBeNull();
    });

    it('takes kami.media.delete to delete', function () {
        mediaPage($this->media, role: ['kami.media.view', 'kami.media.update'])->assertActionHidden(DeleteAction::class);
    });
});
