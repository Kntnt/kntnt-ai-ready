<?php
/**
 * Unit tests for the llms.txt singleton provider.
 *
 * Index_Provider is a singleton provider — a rule matching exactly one path
 * (docs/spec/llms-txt.md §4.1). It matches the home-relative `/llms.txt` to a
 * version-stamped identity, delegates generation to Index_Builder as text/plain,
 * advertises nothing in Release 2, and declares its exact serve pattern so the
 * early router can serve a warm aggregate without consulting the provider.
 *
 * @package Tests\Unit
 * @since   0.2.0
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use Kntnt\Ai_Ready\Core\Artifact\Discovery_Context;
use Kntnt\Ai_Ready\Core\Artifact\Identity;
use Kntnt\Ai_Ready\Core\Artifact\Link_Relation;
use Kntnt\Ai_Ready\Core\Artifact\Request;
use Kntnt\Ai_Ready\Core\Cache\Cache_Version;
use Kntnt\Ai_Ready\Core\Markdown_Alternate;
use Kntnt\Ai_Ready\Llms\Index_Builder;
use Kntnt\Ai_Ready\Llms\Index_Provider;

beforeEach(function (): void {
    $this->builder = Mockery::mock(Index_Builder::class);
    $this->version = Mockery::mock(Cache_Version::class);
    $this->locator = Mockery::mock(Markdown_Alternate::class);
    $this->provider = new Index_Provider($this->builder, $this->version, $this->locator);
});

describe('Index_Provider::match', function (): void {

    it('refuses the singleton outside the configured installation', function (): void {
        Functions\when('get_option')->justReturn('https://example.com/blog');
        Functions\when('wp_parse_url')->alias(fn(string $url, int $component = -1): mixed => parse_url($url, $component));
        $this->version->shouldReceive('current')->andReturn(8);
        $provider = new Index_Provider($this->builder, $this->version, new Markdown_Alternate());

        expect($provider->match(new Request('GET', '/llms.txt')))->toBeNull();
        expect($provider->match(new Request('GET', '/blog/llms.txt'))?->key)->toBe('llms-v8');
    });

    it('matches /llms.txt to a version-stamped, source-less identity', function (): void {
        $this->locator->shouldReceive('home_relative')->with('/llms.txt')->andReturn('/llms.txt');
        $this->version->shouldReceive('current')->andReturn(8);

        $identity = $this->provider->match(new Request('GET', '/llms.txt'));

        expect($identity)->toBeInstanceOf(Identity::class);
        expect($identity->kind)->toBe('llms-txt');
        expect($identity->key)->toBe('llms-v8');
        expect($identity->source_id)->toBe(0);
    });

    it('returns null for any other path', function (): void {
        $this->locator->shouldReceive('home_relative')->with('/about')->andReturn('/about');

        expect($this->provider->match(new Request('GET', '/about')))->toBeNull();
    });

});

describe('Index_Provider::generate', function (): void {

    it('returns a text/plain artifact built by the index builder', function (): void {
        $this->builder->shouldReceive('build')->andReturn("# My Site\n");

        $artifact = $this->provider->generate(new Identity('llms-txt', 'llms-v8'));

        expect($artifact->bytes)->toBe("# My Site\n");
        expect($artifact->content_type)->toBe('text/plain; charset=utf-8');
        expect($artifact->last_modified)->toBeInt();
    });

});

describe('Index_Provider::advertise', function (): void {

    it('advertises nothing for a page-scoped (non-null post) context', function (): void {
        expect($this->provider->advertise(new Discovery_Context(new WP_Post())))->toBe([]);
    });

    it('advertises the llms.txt singleton on the site-scoped (null-post) call', function (): void {
        Functions\when('get_option')->justReturn('https://example.com');
        Functions\when('home_url')->alias(fn(string $path = ''): string => 'https://example.com' . $path);

        $relations = $this->provider->advertise(new Discovery_Context(null));

        expect($relations)->toHaveCount(1);
        expect($relations[0])->toBeInstanceOf(Link_Relation::class);
        expect($relations[0]->href)->toBe('https://example.com/llms.txt');
        expect($relations[0]->rel)->toBe('related');
        expect($relations[0]->type)->toBe('text/plain');
    });

});

describe('Index_Provider::serve_pattern', function (): void {

    it('declares the exact /llms.txt plain-text serve shape', function (): void {
        $pattern = $this->provider->serve_pattern();

        expect($pattern->match)->toBe('exact');
        expect($pattern->kind)->toBe('llms-txt');
        expect($pattern->path)->toBe('/llms.txt');
        expect($pattern->key)->toBe('llms');
        expect($pattern->content_type)->toBe('text/plain; charset=utf-8');
        expect($pattern->canonical)->toBeFalse();
        expect($pattern->versioned)->toBeTrue();
    });

});
