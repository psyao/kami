<?php

declare(strict_types=1);

use Psyao\Kami\Content\Blocks\Image;
use Psyao\Kami\Content\Blocks\Video;
use Workbench\App\Content\Article;
use Workbench\App\Content\Blocks\Callout;
use Workbench\App\Content\Blocks\Slideshow;
use Workbench\App\Content\Footer;
use Workbench\App\Content\Home;
use Workbench\App\Content\Label;
use Workbench\App\Content\Page;
use Workbench\App\Content\Project;
use Workbench\App\Content\Tag;
use Workbench\App\Content\Testimonial;
use Workbench\App\Forms\ContactForm;

// The Workbench Site's declarations: two Sites sharing two Locales, so tests never assume a single one.
return [

    'types' => [
        Article::class,
        Page::class,
        Label::class,
        Tag::class,
        Project::class,
        Home::class,
        Testimonial::class,
        Footer::class,
    ],

    'forms' => [
        ContactForm::class,
    ],

    'blocks' => [
        Callout::class,
        Slideshow::class,
        Image::class,
        Video::class,
    ],

    'menus' => [
        'primary' => ['depth' => 2],
        'footer' => [],
    ],

    'roles' => [
        'administrator' => ['kami.*'],
        'editor' => ['kami.entries.*.view', 'kami.entries.*.create', 'kami.entries.*.update', 'kami.media.view', 'kami.media.create', 'kami.media.update', 'kami.form-submissions.view', 'kami.menus.manage'],
    ],

    'sites' => [
        'default' => [
            'url' => 'http://localhost',
            'locales' => ['fr', 'en'],
            'timezone' => 'Europe/Zurich',
        ],
        'blog' => [
            'url' => 'http://blog.localhost',
            'locales' => ['en'],
            'timezone' => 'Europe/London',
        ],
    ],

];
