<?php
declare(strict_types=1);

namespace PunktDe\Form\Persistence\Tests\Functional\Domain\Repository;

/*
 *  (c) 2026 punkt.de GmbH - Karlsruhe, Germany - https://punkt.de
 *  All rights reserved.
 */

use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Utility\ObjectAccess;
use PunktDe\Form\Persistence\Authorization\Service\ContentDimensionAccessibilityService;
use PunktDe\Form\Persistence\Authorization\Service\SiteAccessibilityService;
use PunktDe\Form\Persistence\Domain\Model\FormData;
use PunktDe\Form\Persistence\Domain\Repository\FormDataRepository;

class FormDataRepositoryTest extends FunctionalTestCase
{

    protected const DIMENSIONS_EN = ['language' => ['en']];
    protected const DIMENSIONS_DE = ['language' => ['de']];

    protected static $testablePersistenceEnabled = true;

    /**
     * @var FormDataRepository
     */
    protected $formDataRepository;

    /**
     * @var object
     */
    protected $originalSiteAccessibilityService;

    /**
     * @var object
     */
    protected $originalDimensionAccessibilityService;

    public function setUp(): void
    {
        parent::setUp();
        $this->formDataRepository = $this->objectManager->get(FormDataRepository::class);
        $this->originalSiteAccessibilityService = ObjectAccess::getProperty($this->formDataRepository, 'siteAccesibilityService', true);
        $this->originalDimensionAccessibilityService = ObjectAccess::getProperty($this->formDataRepository, 'dimensionAccesibilityService', true);
    }

    public function tearDown(): void
    {
        // the repository is a singleton, so hand it back the way it was found
        $this->inject($this->formDataRepository, 'siteAccesibilityService', $this->originalSiteAccessibilityService);
        $this->inject($this->formDataRepository, 'dimensionAccesibilityService', $this->originalDimensionAccessibilityService);
        $this->inject($this->formDataRepository, 'accessibleSites', []);
        $this->inject($this->formDataRepository, 'accessibleDimensions', []);
        parent::tearDown();
    }

    /**
     * @test
     */
    public function accessibleSitesAndDimensionsAreCollectedFromTheStoredFormData(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_DE, 'contact', 'v1', '2021-06-03 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_DE, 'newsletter', 'v1', '2021-06-04 10:00:00');
        $this->initializeRepository();

        $accessibleSites = array_values($this->formDataRepository->getAccessibleSites());
        sort($accessibleSites);
        self::assertSame(['site-a', 'site-b'], $accessibleSites);

        $accessibleDimensions = array_values(ObjectAccess::getProperty($this->formDataRepository, 'accessibleDimensions', true));
        sort($accessibleDimensions);
        $expectedDimensions = [$this->dimensionsHash(self::DIMENSIONS_EN), $this->dimensionsHash(self::DIMENSIONS_DE)];
        sort($expectedDimensions);
        self::assertSame($expectedDimensions, $accessibleDimensions);
    }

    /**
     * @test
     */
    public function onlySitesGrantedToTheUserAreAccessible(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->initializeRepository(['site-b']);

        self::assertSame(['site-b'], array_values($this->formDataRepository->getAccessibleSites()));
    }

    /**
     * @test
     */
    public function nothingIsAccessibleWithoutStoredFormData(): void
    {
        $this->initializeRepository();

        self::assertSame([], $this->formDataRepository->getAccessibleSites());
        self::assertSame([], $this->formDataRepository->findAllUniqueForms());
    }

    /**
     * @test
     */
    public function findAllUniqueFormsReturnsOneEntryPerSiteFormVersionAndDimension(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-03 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v2', '2021-06-06 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-04 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-05 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_DE, 'contact', 'v1', '2021-05-31 10:00:00');
        $this->initializeRepository();

        // newest submission first
        self::assertSame([
            ['site-a', 'contact', 'v2', $this->dimensionsHash(self::DIMENSIONS_EN), 1, '2021-06-06 10:00:00'],
            ['site-b', 'contact', 'v1', $this->dimensionsHash(self::DIMENSIONS_EN), 2, '2021-06-05 10:00:00'],
            ['site-a', 'contact', 'v1', $this->dimensionsHash(self::DIMENSIONS_EN), 3, '2021-06-03 10:00:00'],
            ['site-a', 'contact', 'v1', $this->dimensionsHash(self::DIMENSIONS_DE), 1, '2021-05-31 10:00:00'],
        ], $this->summarize($this->formDataRepository->findAllUniqueForms()));
    }

    /**
     * @test
     */
    public function findAllUniqueFormsReturnsAStoredFormDataObjectForEveryEntry(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->initializeRepository();

        $uniqueForms = $this->formDataRepository->findAllUniqueForms();

        self::assertCount(1, $uniqueForms);
        self::assertSame([0, 'entryCount', 'latestDate'], array_keys($uniqueForms[0]));
        self::assertInstanceOf(FormData::class, $uniqueForms[0][0]);
        self::assertNotNull($this->persistenceManager->getIdentifierByObject($uniqueForms[0][0]));
        self::assertSame(self::DIMENSIONS_EN, $uniqueForms[0][0]->getContentDimensions());
        self::assertSame(['name' => 'Jane Doe'], $uniqueForms[0][0]->getFormData());
    }

    /**
     * @test
     */
    public function findAllUniqueFormsOnlyReturnsFormsOfAccessibleSites(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-03 10:00:00');
        $this->initializeRepository(['site-a']);

        self::assertSame([
            ['site-a', 'contact', 'v1', $this->dimensionsHash(self::DIMENSIONS_EN), 1, '2021-06-01 10:00:00'],
        ], $this->summarize($this->formDataRepository->findAllUniqueForms()));
    }

    /**
     * @test
     */
    public function findAllUniqueFormsOnlyReturnsFormsOfAccessibleDimensions(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_DE, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->createFormData('site-a', self::DIMENSIONS_DE, 'contact', 'v1', '2021-06-03 10:00:00');
        $this->initializeRepository(null, [self::DIMENSIONS_DE]);

        self::assertSame([
            ['site-a', 'contact', 'v1', $this->dimensionsHash(self::DIMENSIONS_DE), 2, '2021-06-03 10:00:00'],
        ], $this->summarize($this->formDataRepository->findAllUniqueForms()));
    }

    /**
     * @test
     */
    public function findAllUniqueFormsReturnsNothingIfNoSiteIsAccessible(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->initializeRepository([]);

        self::assertSame([], $this->formDataRepository->findAllUniqueForms());
    }

    /**
     * @test
     */
    public function deactivateSecurityChecksMakesTheFormDataOfAllSitesAccessible(): void
    {
        $this->createFormData('site-a', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-01 10:00:00');
        $this->createFormData('site-b', self::DIMENSIONS_EN, 'contact', 'v1', '2021-06-02 10:00:00');
        $this->initializeRepository([]);
        self::assertSame([], $this->formDataRepository->getAccessibleSites());

        $this->formDataRepository->deactivateSecurityChecks();

        $accessibleSites = array_values($this->formDataRepository->getAccessibleSites());
        sort($accessibleSites);
        self::assertSame(['site-a', 'site-b'], $accessibleSites);
        self::assertCount(1, $this->formDataRepository->findByFormProperties('contact', 'v1', 'site-b', $this->dimensionsHash(self::DIMENSIONS_EN)));
    }

    /**
     * Persists the fixtures created so far and lets the repository pick up what the current user may access.
     *
     * @param string[]|null $accessibleSites null grants access to all sites
     * @param array<int, array<string, string[]>>|null $accessibleDimensions null grants access to all dimension combinations
     */
    protected function initializeRepository(?array $accessibleSites = null, ?array $accessibleDimensions = null): void
    {
        $this->persistenceManager->persistAll();
        $this->persistenceManager->clearState();

        $siteAccessibilityService = $this->createMock(SiteAccessibilityService::class);
        $siteAccessibilityService->method('isSiteAccessible')->willReturnCallback(static function (string $site) use ($accessibleSites) {
            return $accessibleSites === null || in_array($site, $accessibleSites, true);
        });
        $this->inject($this->formDataRepository, 'siteAccesibilityService', $siteAccessibilityService);

        $dimensionAccessibilityService = $this->createMock(ContentDimensionAccessibilityService::class);
        $dimensionAccessibilityService->method('isDimensionCombinationAccessible')->willReturnCallback(static function (array $dimensionCombination) use ($accessibleDimensions) {
            return $accessibleDimensions === null || in_array($dimensionCombination, $accessibleDimensions, false);
        });
        $this->inject($this->formDataRepository, 'dimensionAccesibilityService', $dimensionAccessibilityService);

        $this->formDataRepository->initializeObject();
    }

    /**
     * @param array<string, string[]> $contentDimensions
     */
    protected function createFormData(string $siteName, array $contentDimensions, string $formIdentifier, string $hash, string $date): void
    {
        $this->formDataRepository->add((new FormData())
            ->setSiteName($siteName)
            ->setContentDimensions($contentDimensions)
            ->setFormIdentifier($formIdentifier)
            ->setHash($hash)
            ->setDate(new \DateTime($date))
            ->setFormData(['name' => 'Jane Doe']));
    }

    /**
     * @param array<string, string[]> $contentDimensions
     */
    protected function dimensionsHash(array $contentDimensions): string
    {
        return (new FormData())->setContentDimensions($contentDimensions)->getDimensionsHash();
    }

    /**
     * @param iterable<int, array<int|string, mixed>> $uniqueForms
     * @return array<int, array<int, mixed>>
     */
    protected function summarize(iterable $uniqueForms): array
    {
        $summary = [];
        foreach ($uniqueForms as $uniqueForm) {
            /** @var FormData $formData */
            $formData = $uniqueForm[0];
            $summary[] = [
                $formData->getSiteName(),
                $formData->getFormIdentifier(),
                $formData->getHash(),
                $formData->getDimensionsHash(),
                $uniqueForm['entryCount'],
                (new \DateTime($uniqueForm['latestDate']))->format('Y-m-d H:i:s'),
            ];
        }
        return $summary;
    }
}
