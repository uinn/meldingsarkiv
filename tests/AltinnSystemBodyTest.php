<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * docs/altinn/system.json is a template: every institution fills in its orgnr, short name and Maskinporten
 * client. Filled in, the body posted to Altinn's systemregister must pass Altinn's own validation rules
 * (SystemRegisterController + ValidationErrors in Altinn/altinn-authentication).
 */
final class AltinnSystemBodyTest extends TestCase
{
    private const FILE = __DIR__ . '/../docs/altinn/system.json';

    private const RESOURCES = [
        'nav_sykepenger_inntektsmelding',
        'nav_sykepenger_sykmelding',
        'nav_sykepenger_soeknad',
        'nav_foreldrepenger_inntektsmelding',
        'nav_sykdom-i-familien_inntektsmelding',
    ];

    /** The template filled in the way docs/altinn/README.md describes. */
    public static function filled(string $orgnr = '999999999', string $clientId = '00000000-0000-4000-8000-000000000001'): string
    {
        return strtr((string) file_get_contents(self::FILE), [
            'SETT_INN_ORGNR'     => $orgnr,
            'SETT_INN_KORTNAVN'  => 'Testhøgskolen',
            'SETT_INN_CLIENT_ID' => $clientId,
        ]);
    }

    public function testTemplateHoldsPlaceholdersOnly(): void
    {
        $text = (string) file_get_contents(self::FILE);
        $b = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('SETT_INN_ORGNR_inntektsmelding-arkiv', $b['id']);
        self::assertSame('0192:SETT_INN_ORGNR', $b['vendor']['ID']);
        self::assertSame(['SETT_INN_CLIENT_ID'], $b['clientId']);
        self::assertDoesNotMatchRegularExpression('/\b\d{9}\b/', $text, 'no real orgnr in the template');
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-/i', $text, 'no real client id in the template');
    }

    public function testFilledBodyFollowsAltinnRules(): void
    {
        $text = self::filled();
        self::assertStringNotContainsString('SETT_INN', $text);
        $b = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('0192:999999999', $b['vendor']['ID']);
        self::assertSame('999999999_inntektsmelding-arkiv', $b['id']);
        self::assertStringStartsWith(substr($b['vendor']['ID'], 5) . '_', $b['id']);
        self::assertDoesNotMatchRegularExpression('/\s/', $b['id']);
        foreach (['name', 'description'] as $field) {
            foreach (['nb', 'nn', 'en'] as $lang) {
                self::assertNotSame('', trim($b[$field][$lang] ?? ''), "$field.$lang missing");
            }
        }
        $values = array_map(fn ($r) => $r['resource'][0]['value'], $b['rights']);
        self::assertSame(self::RESOURCES, $values);
        foreach ($b['rights'] as $r) {
            self::assertSame('urn:altinn:resource', $r['resource'][0]['id']);
            self::assertCount(1, $r['resource']);
        }
        self::assertSame([], $b['accessPackages']);
        self::assertSame([], $b['allowedRedirectUrls']);
        self::assertTrue($b['isVisible']);
        self::assertSame(['00000000-0000-4000-8000-000000000001'], $b['clientId']);
    }
}
