<?php

declare(strict_types=1);

use ChurchCMS\Modules\Documents\DocumentService;
use ChurchCMS\Modules\EducationPrograms\EducationProgramService;
use ChurchCMS\Modules\Events\EventService;
use ChurchCMS\Modules\Organizations\OrganizationService;
use ChurchCMS\Modules\Pages\PageService;
use ChurchCMS\Modules\People\PeopleService;
use ChurchCMS\Modules\Publications\PublicationService;
use ChurchCMS\Modules\Search\PublicSearchService;

require dirname(__DIR__) . '/core.php';

$siteKey = 'search-smoke';
$root = OrganizationService::fromDatabase()->ensureSiteRoot(
    'Тестовый приход поиска',
    'parish',
    $siteKey,
);

$documents = DocumentService::fromDatabase();

$publicId = $documents->createDraft(
    title: 'Указ о приходском собрании',
    ownerOrganizationPublicId: $root->publicId,
    siteKey: $siteKey,
    documentType: 'decree',
    documentNumber: '42',
    summary: 'Публичный документ для проверки поиска.',
);
$documents->publish($publicId, $siteKey);
$documents->setVisibility($publicId, 'public', $siteKey);

$privateId = $documents->createDraft(
    title: 'Указ внутренний служебный',
    ownerOrganizationPublicId: $root->publicId,
    siteKey: $siteKey,
    documentType: 'decree',
    summary: 'Этот документ не должен попадать в публичный поиск.',
);
$documents->publish($privateId, $siteKey);

$result = PublicSearchService::fromDatabase()->search('Указ', $siteKey);
$urls = array_map(
    static fn(array $item): string => (string) ($item['url'] ?? ''),
    $result['items'],
);

$publicUrl = '/documents/' . rawurlencode($publicId);
$privateUrl = '/documents/' . rawurlencode($privateId);

if (!in_array($publicUrl, $urls, true)) {
    fwrite(STDERR, "Публичный документ не найден поиском.\n");
    exit(1);
}

if (in_array($privateUrl, $urls, true)) {
    fwrite(STDERR, "Приватный документ попал в публичный поиск.\n");
    exit(1);
}

$programs = EducationProgramService::fromDatabase();
$programId = $programs->createDraft(
    ownerOrganizationPublicId: $root->publicId,
    title: 'Приходская история для начинающих',
    educationLevel: 'дополнительное образование',
    studyForm: 'очная',
    durationMonths: 6,
    qualification: 'свидетельство слушателя',
    admissionNote: '',
    summary: 'Программа по истории Церкви.',
    descriptionInput: '',
    siteKey: $siteKey,
);

$draftId = $programs->createDraft(
    ownerOrganizationPublicId: $root->publicId,
    title: 'Закрытая программа церковной истории',
    educationLevel: 'дополнительное образование',
    studyForm: 'заочная',
    durationMonths: 3,
    qualification: null,
    admissionNote: '',
    summary: 'Черновик не должен попадать в публичный поиск.',
    descriptionInput: '',
    siteKey: $siteKey,
);

$programs->publish($programId, $siteKey);

$publications = PublicationService::fromDatabase();
$publicationId = $publications->createDraft(
    title: 'Приходская новость для проверки поиска',
    excerpt: 'Публичная новость прихода.',
    siteKey: $siteKey,
    ownerOrganizationPublicId: $root->publicId,
);
$publications->publish($publicationId);

$pages = PageService::fromDatabase();
$pageId = $pages->createDraft(
    title: 'Приходская страница для проверки поиска',
    bodyInput: 'Публичная страница прихода.',
    siteKey: $siteKey,
    ownerOrganizationPublicId: $root->publicId,
);
$pages->publish($pageId, $siteKey);

PeopleService::fromDatabase()->createPerson(
    displayName: 'Приходской регент',
    ownerOrganizationPublicId: $root->publicId,
    siteKey: $siteKey,
    biographyHtml: 'Служит в приходе.',
);

$events = EventService::fromDatabase();
$eventId = $events->create(
    title: 'Приходской праздник',
    startsAt: gmdate('Y-m-d H:i:s'),
    ownerOrganizationPublicId: $root->publicId,
    siteKey: $siteKey,
    locationName: 'Приходской дом',
    excerpt: 'Праздник прихода.',
);
$events->publish($eventId, $siteKey);

$allTypesSearch = PublicSearchService::fromDatabase()->search('приход', $siteKey);
$foundTypes = array_values(array_unique(array_column($allTypesSearch['items'], 'type')));
$expectedTypes = [
    'publication',
    'page',
    'document',
    'person',
    'event',
    'education_program',
];
$missingTypes = array_values(array_diff($expectedTypes, $foundTypes));
if ($missingTypes !== []) {
    fwrite(
        STDERR,
        'Публичный поиск не вернул типы: ' . implode(', ', $missingTypes) . "\n",
    );
    exit(1);
}

$programSearch = PublicSearchService::fromDatabase()->search('история', $siteKey);
$programUrls = array_map(
    static fn(array $item): string => (string) ($item['url'] ?? ''),
    $programSearch['items'],
);
$programUrl = '/education/programs/' . rawurlencode($programId);
$draftUrl = '/education/programs/' . rawurlencode($draftId);

if (!in_array($programUrl, $programUrls, true)) {
    fwrite(STDERR, "Опубликованная образовательная программа не найдена поиском.\n");
    exit(1);
}

if (in_array($draftUrl, $programUrls, true)) {
    fwrite(STDERR, "Черновик образовательной программы попал в публичный поиск.\n");
    exit(1);
}

$qualificationSearch = PublicSearchService::fromDatabase()->search('свидетельство', $siteKey);
$qualificationUrls = array_map(
    static fn(array $item): string => (string) ($item['url'] ?? ''),
    $qualificationSearch['items'],
);
if (!in_array($programUrl, $qualificationUrls, true)) {
    fwrite(STDERR, "Образовательная программа не найдена по квалификации.\n");
    exit(1);
}

try {
    PublicSearchService::fromDatabase()->search('x', $siteKey);
    fwrite(STDERR, "Поиск принял слишком короткий запрос.\n");
    exit(1);
} catch (InvalidArgumentException) {
}

echo "Публичный поиск: OK\n";
