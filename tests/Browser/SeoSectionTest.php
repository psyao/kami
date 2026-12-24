<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Psyao\Kami\Content\Actions\SaveEntry;
use Workbench\App\Content\Article;

uses(RefreshDatabase::class);

it('opens the SEO section, counts the Meta title as one types, and keeps the edit screen accessible', function () {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada']);
    $page = signIn();

    assertAxeClean($page->navigate("/admin/articles/{$entry->id}/edit")
        ->press('SEO')
        ->assertSee('Hide from search engines')
        ->assertSee('0 characters, about 60 shown')
        ->fill('[id="form.meta_title"]', 'Un titre')
        ->assertSee('8 characters, about 60 shown'), admin: true)
        ->assertNoJavaScriptErrors();

    // Open, not only in the DOM.
    expect($page->script("document.getElementById('form.meta_title').checkVisibility()"))->toBeTrue();
});

it('counts none, one and several characters each in their own form as one types', function (string $locale, string $none, string $one, string $several) {
    $entry = resolve(SaveEntry::class)->handle(Article::class, ['title' => 'Bonjour', 'author' => 'Ada']);
    $page = signIn();
    app()->setLocale($locale);

    $page->navigate("/admin/articles/{$entry->id}/edit")
        ->press('SEO')
        ->assertSee($none)
        ->fill('[id="form.meta_title"]', 'é')
        ->assertSee($one)
        ->fill('[id="form.meta_title"]', 'été')
        ->assertSee($several)
        ->assertNoJavaScriptErrors();
})->with([
    'English' => ['en', '0 characters, about 60 shown', '1 character, about 60 shown', '3 characters, about 60 shown'],
    'French' => ['fr', '0 caractère, environ 60 affichés', '1 caractère, environ 60 affichés', '3 caractères, environ 60 affichés'],
]);
