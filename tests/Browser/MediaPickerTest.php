<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Psyao\Kami\Content\Actions\SaveEntry;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Media\Actions\SaveMedia;
use Workbench\App\Content\Project;

uses(RefreshDatabase::class);

it('tells two items of one name apart by sight and by accessible name, and keeps the one picked recognisable', function (): void {
    Storage::fake('local');
    Storage::fake('public');

    // The same file twice, on the same day.
    foreach (['08:00:00', '09:30:00'] as $time) {
        $ids[] = $id = resolve(SaveMedia::class)->handle(fixture('media/pixel.png'))->id;
        DB::table('kami_media')->where('id', $id)->update(['size' => 1024, 'created_at' => "2026-12-03 {$time}"]);
    }

    $entry = resolve(SaveEntry::class)->handle(Project::class, ['title' => 'Kami'], locale: 'fr');
    $option = fn (string $time): string => "internal:role=option[name=\"pixel, 1.0 KB · Dec 3, 2026 {$time}\"s]";

    $page = signIn()->navigate("/admin/projects/{$entry->id}/edit")
        ->click('internal:role=button[name="Cover image"s]')
        ->fill('internal:role=combobox[name="Cover image: "i]', 'pixel')
        ->assertPresent($option('9:00:00 AM'))
        ->assertPresent($option('10:30:00 AM'));

    assertAxeClean($page, admin: true)
        ->click($option('10:30:00 AM'))
        ->press('internal:role=button[name="Save changes"s]')
        ->assertSee('Saved')
        ->assertNoJavaScriptErrors();

    expect(Entry::query()->withUnpublished()->findOrFail($entry->id)->cover?->id)->toBe($ids[1]);

    $url = "/admin/projects/{$entry->id}/edit";

    foreach ([visit($url)->inDarkMode(), visit($url)->on()->mobile()] as $page) {
        assertAxeClean($page->assertSee('Dec 3, 2026 10:30:00 AM'), admin: true)->assertNoJavaScriptErrors();
    }
});
