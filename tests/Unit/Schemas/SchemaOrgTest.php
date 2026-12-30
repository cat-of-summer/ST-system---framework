<?php

namespace ST_system\Tests\Unit\Schemas;

use ST_system\Schemas\DefaultSchema;
use ST_system\Schemas\SchemaOrg\AboutPage;
use ST_system\Schemas\SchemaOrg\Article;
use ST_system\Schemas\SchemaOrg\BlogPosting;
use ST_system\Schemas\SchemaOrg\BreadcrumbList;
use ST_system\Schemas\SchemaOrg\Common\Entity;
use ST_system\Schemas\SchemaOrg\Common\Reference;
use ST_system\Schemas\SchemaOrg\CreativeWork;
use ST_system\Schemas\SchemaOrg\FaqPage;
use ST_system\Schemas\SchemaOrg\Organization;
use ST_system\Schemas\SchemaOrg\Person;
use ST_system\Schemas\SchemaOrg\Product;
use ST_system\Schemas\SchemaOrg\Product\Offer;
use ST_system\Schemas\SchemaOrg\Service;
use ST_system\Tests\TestCase;

final class SchemaOrgTest extends TestCase {

    /** Достаёт JSON из <script type="application/ld+json">. */
    private static function jsonLd(string $html): array {
        self::assertMatchesRegularExpression('~^<script type="application/ld\+json">.*</script>$~s', $html);

        return json_decode(substr($html, strlen('<script type="application/ld+json">'), -strlen('</script>')), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function organizationData(): array {
        // Пример из docs/src/Schemas/SchemaOrg/Organization.php.md.
        return [
            'id'          => 'https://example.com/#organization',
            'name'        => 'ГК Хевел',
            'legal_name'  => 'ООО «Хевел Ритейл»',
            'tax_id'      => '2124045449',
            'identifiers' => [['property_id' => 'ОГРН', 'name' => 'ОГРН', 'value' => '1182130009687']],
            'url'         => 'https://example.com/',
            'logo'        => ['url' => 'https://example.com/logo.png', 'width' => 512, 'height' => 512],
            'telephone'   => '+7-495-933-06-03',
            'email'       => 'info@example.com',
            'address'     => [
                'street_address'   => 'ул. Профсоюзная, д. 65, к. 1',
                'address_locality' => 'Москва',
                'postal_code'      => '117342',
                'address_country'  => 'RU',
            ],
            'geo'            => ['latitude' => '55.65336', 'longitude' => '37.53811'],
            'area_served'    => 'Россия',
            'contact_points' => [['contact_type' => 'sales', 'telephone' => '+7-495-933-06-03', 'available_language' => ['Russian']]],
            'same_as'        => ['https://vk.ru/example'],
        ];
    }

    public function testOrganizationFromDocs(): void {
        $data = self::jsonLd(Organization::create()->fill(self::organizationData())->print());

        $this->assertSame('https://schema.org', $data['@context']);
        $this->assertSame('Organization', $data['@type']);
        $this->assertSame('https://example.com/#organization', $data['@id']);
        $this->assertSame('ООО «Хевел Ритейл»', $data['legalName']);
        $this->assertSame('2124045449', $data['taxID']);
        $this->assertSame(['@type' => 'Country', 'name' => 'Россия'], $data['areaServed']);
        $this->assertSame(['https://vk.ru/example'], $data['sameAs']);
        $this->assertSame('PostalAddress', $data['address']['@type']);
        $this->assertSame('Москва', $data['address']['addressLocality']);
        $this->assertSame('ImageObject', $data['logo']['@type']);
        $this->assertSame('PropertyValue', $data['identifier'][0]['@type']);
        $this->assertSame('ContactPoint', $data['contactPoint'][0]['@type']);
        $this->assertArrayNotHasKey('geo', $data);
    }

    public function testOrganizationMovesGeoIntoPlace(): void {
        $data = Organization::create()->fill(self::organizationData())->toArray();

        $this->assertSame('Place', $data['location']['@type']);
        $this->assertSame('GeoCoordinates', $data['location']['geo']['@type']);
        $this->assertSame('55.65336', $data['location']['geo']['latitude']);
        $this->assertSame('Москва', $data['location']['address']['addressLocality']);
        $this->assertArrayNotHasKey('geo', $data['address']);
    }

    public function testOrganizationExplicitLocationWins(): void {
        $data = Organization::create()->fill([
            'id'       => 'https://example.com/#org',
            'name'     => 'Org',
            'geo'      => ['latitude' => '1', 'longitude' => '2'],
            'location' => ['name' => 'Офис', 'geo' => ['latitude' => '3', 'longitude' => '4']],
        ])->toArray();

        $this->assertSame('Офис', $data['location']['name']);
        $this->assertSame('3', $data['location']['geo']['latitude']);
    }

    public function testJsonLdEscapesClosingScriptTag(): void {
        $html = Organization::create()->fill(['id' => 'x', 'name' => '</script><b>'])->print();

        $this->assertStringNotContainsString('</script><b>', $html);
        $this->assertSame('</script><b>', self::jsonLd($html)['name']);
    }

    public function testMissingRequiredFieldThrows(): void {
        $this->expectException(\Exception::class);

        Organization::create()->fill(['name' => 'No id']);
    }

    public function testPrintBeforeFillThrows(): void {
        $this->expectException(\Exception::class);

        Organization::create()->print();
    }

    public function testBreadcrumbList(): void {
        $data = self::jsonLd(BreadcrumbList::create()->fill(['items' => [
            ['position' => '1', 'name' => 'Главная', 'item' => 'https://example.com/'],
            ['position' => 2, 'name' => 'Каталог'],
        ]])->print());

        $this->assertSame('BreadcrumbList', $data['@type']);
        $this->assertSame(1, $data['itemListElement'][0]['position']);
        $this->assertSame('https://example.com/', $data['itemListElement'][0]['item']);
        $this->assertSame('Каталог', $data['itemListElement'][1]['name']);
    }

    public function testFaqPageStripsTags(): void {
        $data = self::jsonLd(FaqPage::create()->fill(['questions' => [
            ['question' => '<b>Как?</b>', 'answer' => 'Вот &amp; так'],
        ]])->print());

        $this->assertSame('FAQPage', $data['@type']);
        $this->assertSame('Question', $data['mainEntity'][0]['@type']);
        $this->assertSame('Как?', $data['mainEntity'][0]['name']);
        $this->assertSame('Вот & так', $data['mainEntity'][0]['acceptedAnswer']['text']);
    }

    public function testProductWithOffer(): void {
        $data = self::jsonLd(Product::create()->fill([
            'name'   => 'Товар',
            'sku'    => 'A-1',
            'offers' => ['price' => '100', 'price_currency' => 'RUB', 'availability' => 'https://schema.org/InStock'],
        ])->print());

        $this->assertSame('Product', $data['@type']);
        $this->assertSame('Offer', $data['offers']['@type']);
        $this->assertSame('RUB', $data['offers']['priceCurrency']);
    }

    public function testInlineSchemaAndHooks(): void {
        $schema = new DefaultSchema([
            'fields'  => ['name' => 'required|string|trim', 'tags' => DefaultSchema::arrayOf('string|trim')],
            'toArray' => fn(DefaultSchema $s) => ['name' => $s->field('name'), 'tags' => $s->field('tags')],
        ]);

        $schema->before(function (array &$data) { $data['name'] .= '!'; })
            ->fill(['name' => '  X ', 'tags' => [' a', 'b ']]);

        $this->assertSame(['name' => 'X !', 'tags' => ['a', 'b']], $schema->toArray());
        $this->assertSame('{"name":"X !","tags":["a","b"]}', $schema->print());
    }

    public function testStructureFollowsFields(): void {
        $service = Service::structure();

        $this->assertSame(['kind' => 'string', 'required' => true], $service['service_type']);
        $this->assertSame(['kind' => 'url', 'required' => false], $service['url']);
        $this->assertSame(['kind' => 'schema', 'types' => [Service\Offer::class], 'required' => false], $service['offers']);
        $this->assertSame('number', Service\Offer::structure()['price']['kind']);
        $this->assertContains('https://schema.org/InStock', Service\Offer::structure()['availability']['values']);
        $this->assertSame(['kind' => 'list', 'of' => ['kind' => 'schema', 'types' => [FaqPage\Question::class]], 'required' => true], FaqPage::structure()['questions']);
        $this->assertSame(['kind' => 'list', 'of' => ['kind' => 'url'], 'required' => false], Article::structure()['image']);
        $this->assertSame('date', Article::structure()['date_published']['kind']);
        $this->assertSame(['kind' => 'reference', 'types' => [Reference::class], 'required' => false], Article::structure()['author']);
        $this->assertSame([Person::class, Reference::class], CreativeWork::structure()['author']['types']);
        $this->assertArrayNotHasKey('type', Article::structure());
    }

    public function testAllListsTypesByName(): void {
        $all = DefaultSchema::all('SchemaOrg');

        $this->assertSame(FaqPage::class, $all['FAQPage']);
        $this->assertSame(BlogPosting::class, $all['BlogPosting']);
        $this->assertArrayNotHasKey('Entity', DefaultSchema::all('SchemaOrg/Common'));

        foreach ($all + DefaultSchema::all('SchemaOrg/Common') as $class)
            foreach ($class::structure() as $name => $field) $this->assertArrayHasKey('required', $field, "{$class}: {$name}");
    }

    public function testErrorsByField(): void {
        $this->assertSame(['url' => ['Invalid URL']], Service::errors(['url' => 'abc'], true));
        $this->assertSame(['service_type'], array_keys(Service::errors(['name' => 'a'])));
        $this->assertSame([], Service::errors(['service_type' => 'a', 'offers' => ['price' => '10.5', 'price_currency' => 'EUR']]));
        $this->assertSame(['image' => ['1.Invalid URL']], Article::errors(['image' => ['https://a.sk/1.png', 'x']], true));
        $this->assertSame(['price_currency', 'availability'], array_keys(Service\Offer::errors(['price' => '1', 'price_currency' => 'евро', 'availability' => 'да'])));
        $this->assertSame(['date_published'], array_keys(Article::errors(['date_published' => 'не дата'], true)));
    }

    /** Точные правила - только для форм: прежние вызовы fill() проходят как раньше. */
    public function testStrictRulesDoNotTouchFill(): void {
        $data = self::jsonLd(Article::create()->fill(['type' => 'TechArticle', 'url' => 'https://a.sk/', 'headline' => 'x', 'image' => ['/a.png'], 'date_published' => 'вчера'])->print());

        $this->assertSame(['TechArticle', ['/a.png'], 'вчера'], [$data['@type'], $data['image'], $data['datePublished']]);
        $this->assertSame('BlogPosting', self::jsonLd(BlogPosting::create()->fill(['url' => 'https://a.sk/', 'headline' => 'x'])->print())['@type']);
        $this->assertSame('AboutPage', self::jsonLd(AboutPage::create()->fill(['url' => 'https://a.sk/', 'name' => 'x'])->print())['@type']);
    }

    public function testEntityPrintsFieldsAsProperties(): void {
        $data = self::jsonLd(CreativeWork::create()->fill([
            'id' => 'https://a.sk/#work', 'name' => 'Кейс', 'description' => '', 'image' => ['https://a.sk/1.png'],
            'date_published' => '2026-12-30', 'author' => ['name' => 'Автор'], 'creator' => ['id' => 'https://a.sk/#owner'],
        ])->print());

        $this->assertSame([
            '@context' => 'https://schema.org', '@type' => 'CreativeWork', '@id' => 'https://a.sk/#work', 'name' => 'Кейс', 'image' => ['https://a.sk/1.png'],
            'datePublished' => '2026-12-30', 'author' => ['@type' => 'Person', 'name' => 'Автор'], 'creator' => ['@id' => 'https://a.sk/#owner'],
        ], $data);
    }

    public function testNameScopeAndPath(): void {
        $this->assertSame('faq-page', FaqPage::name());
        $this->assertSame('schema-org', FaqPage::scope());
        $this->assertSame('schema-org.faq-page', FaqPage::path());
    }

    public function testForeignNamespace(): void {
        $this->assertSame('st-system.tests.unit.schemas.course', Course::path());
        $this->assertSame(['name', 'provider', 'offers'], array_keys(Course::structure()));
        $this->assertSame(['name'], array_keys(Course::errors(['provider' => ['name' => 'x']])));
        $this->assertSame([
            '@context' => 'https://schema.org', '@type' => 'Course', 'name' => 'Курс', 'provider' => ['@type' => 'Person', 'name' => 'Автор'],
        ], self::jsonLd(Course::create()->fill(['name' => 'Курс', 'provider' => ['name' => 'Автор']])->print()));
    }
}

/** Схема проекта: своё пространство имён, вложенные типы - по полному имени класса. */
final class Course extends Entity {
    protected static function getFields(): array {
        return ['name' => 'required|string', 'provider' => [Person::class, 'sometimes'], 'offers' => [self::arrayOf(Offer::class), 'sometimes']];
    }
}
