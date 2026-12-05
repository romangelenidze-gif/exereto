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
    }
}
