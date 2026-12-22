<?php

declare(strict_types=1);

namespace Workbench\App\Content\Blocks;

use Psyao\Kami\Content\Blocks\Block;
use Psyao\Kami\Content\Fields\Media;

/** Images in the editor's order, inside an Article's body. */
final class Slideshow extends Block
{
    public function handle(): string
    {
        return 'slideshow';
    }

    public function fields(): array
    {
        return [Media::make('slides')->multiple()->images()->required()];
    }

    public function view(): string
    {
        return 'kami.blocks.slideshow';
    }
}
