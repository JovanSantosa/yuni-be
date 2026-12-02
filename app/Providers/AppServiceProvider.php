<?php

namespace App\Providers;

use App\Models\Banner;
use App\Models\ProductImage;
use App\Observers\ActivityModelObserver;
use App\Observers\BannerObserver;
use App\Observers\ProductImageObserver;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        ProductImage::observe(ProductImageObserver::class);
        Banner::observe(BannerObserver::class);

        foreach (array_keys(ActivityModelObserver::OBSERVED_MODELS) as $modelClass) {
            $modelClass::observe(ActivityModelObserver::class);
        }

        Scramble::configure()
            ->withDocumentTransformers(function (OpenApi $openApi) {
                $openApi->secure(
                    SecurityScheme::http('bearer')
                );
            });
    }
}
