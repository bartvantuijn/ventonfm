<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ApplicationConfigurationTest extends TestCase
{
    public function test_it_uses_notons_general_provider_conventions(): void
    {
        $this->assertTrue(Model::isUnguarded());
        $this->assertTrue(class_exists('Carbon'));
        $this->assertStringStartsWith('https://', route('discovery'));
    }

    public function test_local_development_keeps_http_urls(): void
    {
        $this->app['env'] = 'local';
        URL::forceScheme(null);
        request()->headers->remove('X-Forwarded-Proto');

        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('http://', route('discovery'));
    }
}
