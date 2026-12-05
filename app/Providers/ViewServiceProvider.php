<?php

namespace App\Providers;

use App\View\Composers\PublicUiComposer;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class ViewServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::composer(
            'components.public-ui.favorites-store',
            [PublicUiComposer::class, 'composeFavoritesStore']
        );

        View::composer(
            'components.public-ui.alert-channels-card',
            [PublicUiComposer::class, 'composeAlertChannelsCard']
        );

        View::composer(
            'components.layouts.search-sheet',
            [PublicUiComposer::class, 'composeSearchSheet']
        );

        View::composer(
            'components.public-ui.showcase-slider',
            [PublicUiComposer::class, 'composeShowcaseSlider']
        );
    }
}
