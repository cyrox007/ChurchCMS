<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Search;

/** Предметные операции публичного поиска; SQL остаётся в адаптере. */
interface PublicSearchStore
{
    /** @return list<array{title:string,excerpt:?string,slug:string}> */
    public function publications(string $pattern, string $siteKey, string $now): array;

    /** @return list<array{title:string,path:string,body_html:?string}> */
    public function pages(string $pattern, string $siteKey, string $now): array;

    /** @return list<array{public_id:string,title:string,summary:?string,document_number:?string}> */
    public function documents(string $pattern, string $siteKey): array;

    /** @return list<array{public_id:string,display_name:string,first_name:?string,middle_name:?string,last_name:?string,biography_html:?string}> */
    public function people(string $pattern, string $siteKey): array;

    /** @return list<array{public_id:string,title:string,excerpt:?string,location_name:?string}> */
    public function events(string $pattern, string $siteKey): array;

    /** @return list<array{public_id:string,title:string,summary:?string,education_level:string,study_form:string,qualification:?string}> */
    public function educationPrograms(string $pattern, string $siteKey): array;
}
