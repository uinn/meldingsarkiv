<?php

declare(strict_types=1);

namespace App\Tests\Domain;

use App\Domain\NameLookup;
use App\Domain\NameResolver;
use App\Domain\PersonName;
use App\Log\Logger;
use App\Storage\StateStore;
use PHPUnit\Framework\TestCase;

// ---------------------------------------------------------------------------
// Test helpers
// ---------------------------------------------------------------------------

final class SpyLogger implements Logger
{
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<string> */
    public array $infos    = [];
    /** @var list<string> */
    public array $errors   = [];

    public function info(string $message): void    { $this->infos[]    = $message; }
    public function warning(string $message): void { $this->warnings[] = $message; }
    public function error(string $message): void   { $this->errors[]   = $message; }
}

final class FakeNameLookup implements NameLookup
{
    private readonly ?PersonName $name;

    /** @param ?string $name "Surname Given" (one word each) */
    public function __construct(?string $name)
    {
        $this->name = $name === null ? null : PersonName::of(...explode(' ', $name, 2));
    }

    public function forFnr(string $fnr): ?PersonName
    {
        return $this->name;
    }
}

final class SpyPrefetchingLookup implements NameLookup, \App\Domain\NamePrefetcher
{
    /** @var list<list<string>> */
    public array $prefetched = [];

    public function forFnr(string $fnr): ?PersonName
    {
        return null;
    }

    public function prefetch(iterable $fnrs): void
    {
        $this->prefetched[] = is_array($fnrs) ? array_values($fnrs) : iterator_to_array($fnrs, false);
    }
}

// ---------------------------------------------------------------------------

final class NameResolverTest extends TestCase
{
    private function makeStore(): StateStore
    {
        $pdo   = new \PDO('sqlite::memory:');
        $store = new StateStore($pdo);
        $store->init();
        return $store;
    }

    // -------------------------------------------------------------------------
    // (a) learn-from-sykmelding then resolve → correct slug, no warning
    // -------------------------------------------------------------------------

    public function testLearnThenSlugReturnsExpectedSlug(): void
    {
        $store  = $this->makeStore();
        $logger = new SpyLogger();
        $resolver = new NameResolver($store, null, $logger);

        $resolver->learnFromSykmelding(['sykmeldt' => ['fnr' => '01010100000', 'navn' => 'Ole Marius Hansen']]);
        $result = $resolver->slugForFnr('01010100000');

        self::assertSame('Ole_Marius_Hansen', $result);
        self::assertEmpty($logger->warnings, 'No warning expected when name is known');
    }

    // -------------------------------------------------------------------------
    // (b) no stored name, lookup returns surname-first → slug
    // -------------------------------------------------------------------------

    public function testLookupFallbackReturnsSlug(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $lookup   = new FakeNameLookup('Hansen Ole');
        $resolver = new NameResolver($store, $lookup, $logger);

        $result = $resolver->slugForFnr('01010100000');

        self::assertSame('Hansen_Ole', $result);
        self::assertEmpty($logger->warnings);
    }

    // -------------------------------------------------------------------------
    // (c) no stored name + $lookup=null → placeholder + warning
    // -------------------------------------------------------------------------

    public function testPlaceholderWhenNoNameAndNoLookup(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $resolver = new NameResolver($store, null, $logger);

        $result = $resolver->slugForFnr('01010100000');

        $hash = substr(sha1('01010100000'), 0, 6);
        self::assertSame("Ukjent_{$hash}", $result);
        self::assertCount(1, $logger->warnings);
        self::assertStringContainsString($hash, $logger->warnings[0]);
        // Must NOT log the full fnr
        self::assertStringNotContainsString('01010100000', $logger->warnings[0]);
    }

    // -------------------------------------------------------------------------
    // (d) result never blank and never starts with '_'
    // -------------------------------------------------------------------------

    public function testResultNeverBlankAndNeverStartsWithUnderscore(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $resolver = new NameResolver($store, null, $logger);

        $slug = $resolver->slugForFnr('99999999999');

        self::assertNotSame('', $slug);
        self::assertStringStartsNotWith('_', $slug);
    }

    // -------------------------------------------------------------------------
    // (e) name with extra/leading spaces and unsafe char slugifies cleanly
    // -------------------------------------------------------------------------

    public function testSlugifyCleansSpacesAndUnsafeChars(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $lookup   = new FakeNameLookup('  Ole/ Hansen  ');
        $resolver = new NameResolver($store, $lookup, $logger);

        $result = $resolver->slugForFnr('01010100000');

        self::assertSame('Ole_Hansen', $result);
        self::assertEmpty($logger->warnings);
    }

    // -------------------------------------------------------------------------
    // (e-ext) Norwegian chars æøåÆØÅ survive slugification
    // -------------------------------------------------------------------------

    public function testNorwegianCharsPreserved(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $lookup   = new FakeNameLookup('Ødegård Bjørn-Åge');
        $resolver = new NameResolver($store, $lookup, $logger);

        $result = $resolver->slugForFnr('01010100000');

        self::assertSame('Ødegård_Bjørn-Åge', $result);
    }

    // -------------------------------------------------------------------------
    // (f) learnFromSykmelding with missing navn does nothing
    // -------------------------------------------------------------------------

    public function testLearnWithMissingNavnDoesNothing(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $resolver = new NameResolver($store, null, $logger);

        $resolver->learnFromSykmelding(['sykmeldt' => ['fnr' => '01010100000']]);

        $hash   = substr(sha1('01010100000'), 0, 6);
        $result = $resolver->slugForFnr('01010100000');

        self::assertSame("Ukjent_{$hash}", $result);
        self::assertCount(1, $logger->warnings, 'Placeholder warning expected when no name stored');
    }

    // -------------------------------------------------------------------------
    // (f-ext) learnFromSykmelding with empty navn does nothing
    // -------------------------------------------------------------------------

    public function testLearnWithEmptyNavnDoesNothing(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $resolver = new NameResolver($store, null, $logger);

        $resolver->learnFromSykmelding(['sykmeldt' => ['fnr' => '01010100000', 'navn' => '']]);

        $hash   = substr(sha1('01010100000'), 0, 6);
        $result = $resolver->slugForFnr('01010100000');

        self::assertSame("Ukjent_{$hash}", $result);
    }

    // -------------------------------------------------------------------------
    // (f-ext) learnFromSykmelding with missing fnr does nothing
    // -------------------------------------------------------------------------

    public function testLearnWithMissingFnrDoesNothing(): void
    {
        $store    = $this->makeStore();
        $logger   = new SpyLogger();
        $resolver = new NameResolver($store, null, $logger);

        $resolver->learnFromSykmelding(['sykmeldt' => ['navn' => 'Ole Hansen']]);

        $slug = $resolver->slugForFnr('01010100000');
        self::assertNotSame('', $slug);
        self::assertStringStartsNotWith('_', $slug);
    }

    // -------------------------------------------------------------------------
    // prefetch: only people without a learned name go to a lookup that can batch
    // -------------------------------------------------------------------------

    public function testPrefetchSendsOnlyUnknownDistinctIdsToABatchingLookup(): void
    {
        $store = $this->makeStore();
        $store->putName('11111111111', 'Kari Nordmann');
        $spy      = new SpyPrefetchingLookup();
        $resolver = new NameResolver($store, $spy, new SpyLogger());

        $resolver->prefetch(['11111111111', '22222222222', '22222222222', '', '33333333333']);

        $this->assertSame([['22222222222', '33333333333']], $spy->prefetched);
    }

    public function testPrefetchWithNothingUnknownDoesNotCallTheLookup(): void
    {
        $store = $this->makeStore();
        $store->putName('11111111111', 'Kari Nordmann');
        $spy      = new SpyPrefetchingLookup();
        $resolver = new NameResolver($store, $spy, new SpyLogger());

        $resolver->prefetch(['11111111111']);

        $this->assertSame([], $spy->prefetched);
    }

    public function testAFailedPrefetchIsLoggedWithoutIdsAndDoesNotStopTheRun(): void
    {
        $failing = new class implements NameLookup, \App\Domain\NamePrefetcher {
            public function forFnr(string $fnr): ?PersonName { return null; }
            public function prefetch(iterable $fnrs): void { throw new \RuntimeException('name API failed (HTTP 503)'); }
        };
        $logger   = new SpyLogger();
        $resolver = new NameResolver($this->makeStore(), $failing, $logger);

        $resolver->prefetch(['22222222222']);

        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('503', $logger->warnings[0]);
        $this->assertStringNotContainsString('22222222222', $logger->warnings[0]);
    }

    public function testPrefetchIsANoOpForLookupsThatCannotBatchOrWithoutLookup(): void
    {
        $store = $this->makeStore();
        (new NameResolver($store, new FakeNameLookup('Hansen Ole'), new SpyLogger()))->prefetch(['22222222222']);
        (new NameResolver($store, null, new SpyLogger()))->prefetch(['22222222222']);
        $this->assertTrue(true, 'no error');
    }

    // -------------------------------------------------------------------------
    // Display name for the PDF: given name first; the slug keeps the file order
    // -------------------------------------------------------------------------

    public function testLookedUpNameIsSurnameFirstInTheSlugAndGivenNameFirstForDisplay(): void
    {
        $resolver = new NameResolver($this->makeStore(), new FakeNameLookup('Hansen Ole'), new SpyLogger());

        $name = $resolver->nameForFnr('01010100000');

        self::assertSame('Hansen_Ole', $name->slug);
        self::assertSame('Ole Hansen', $name->display);
    }

    public function testDisplayNameKeepsCharactersTheSlugDrops(): void
    {
        $lookup = new class implements NameLookup {
            public function forFnr(string $fnr): ?PersonName { return PersonName::of("O'Neil", 'Anne-Kari'); }
        };
        $name = (new NameResolver($this->makeStore(), $lookup, new SpyLogger()))->nameForFnr('01010100000');

        self::assertSame('ONeil_Anne-Kari', $name->slug);
        self::assertSame("Anne-Kari O'Neil", $name->display);
    }

    public function testLearnedSykmeldingNameIsShownAsStored(): void
    {
        $resolver = new NameResolver($this->makeStore(), new FakeNameLookup('Hansen Ole'), new SpyLogger());
        $resolver->learnFromSykmelding(['sykmeldt' => ['fnr' => '01010100000', 'navn' => ' Ole  Marius Hansen ']]);

        $name = $resolver->nameForFnr('01010100000');

        self::assertSame('Ole_Marius_Hansen', $name->slug);
        self::assertSame('Ole Marius Hansen', $name->display);
    }

    public function testNoBreakSpacesLeaveTheSlugAsBeforeAndShowAsPlainSpaces(): void
    {
        $nbsp = "\u{00A0}";
        $lookup = new class implements NameLookup {
            public function forFnr(string $fnr): ?PersonName { return PersonName::of('Aaa', "Bbb\u{00A0}Ccc\u{00A0}"); }
        };
        $resolver = new NameResolver($this->makeStore(), $lookup, new SpyLogger());
        $resolver->learnFromSykmelding(['sykmeldt' => ['fnr' => '01010100001', 'navn' => "Ddd{$nbsp}Eee{$nbsp}"]]);

        // Slugs as the code before the PDF change built them: a no-break space is dropped, not an underscore.
        $legal = $resolver->nameForFnr('01010100000');
        self::assertSame('Aaa_BbbCcc', $legal->slug);
        self::assertSame('Bbb Ccc Aaa', $legal->display);
        $learned = $resolver->nameForFnr('01010100001');
        self::assertSame('DddEee', $learned->slug);
        self::assertSame('Ddd Eee', $learned->display);
    }

    public function testUnknownNameWarnsOnceAndShowsThePlaceholder(): void
    {
        $logger = new SpyLogger();
        $name = (new NameResolver($this->makeStore(), null, $logger))->nameForFnr('01010100000');

        $hash = substr(sha1('01010100000'), 0, 6);
        self::assertSame("Ukjent_{$hash}", $name->slug);
        self::assertSame("Ukjent {$hash}", $name->display);
        self::assertCount(1, $logger->warnings);
    }
}
