<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Publications;

/** Предметные операции над публикациями без привязки к типу хранилища. */
interface PublicationStore
{
    /**
     * @param array{
     *     publicId:string,
     *     siteKey:string,
     *     ownerOrganizationPublicId:?string,
     *     type:string,
     *     status:string,
     *     slug:string,
     *     title:string,
     *     excerpt:string,
     *     bodyHtml:string,
     *     authorName:?string,
     *     syndicationTargets:list<string>,
     *     commentsEnabled:bool,
     *     createdAt:string,
     *     updatedAt:string
     * } $data
     */
    public function create(array $data): int;

    public function findByPublicId(
        string $publicId,
        string $siteKey = 'default',
    ): ?Publication;

    /** Ищет публикацию по глобально уникальному public_id независимо от сайта. */
    public function findByPublicIdAnySite(string $publicId): ?Publication;

    /** Читает публикацию с блокировкой в рамках текущей атомарной операции. */
    public function findForUpdateByPublicId(
        string $publicId,
        string $siteKey = 'default',
    ): ?Publication;

    /**
     * @param array{
     *     type:string,
     *     slug:string,
     *     title:string,
     *     excerpt:string,
     *     bodyHtml:string,
     *     authorName:?string,
     *     syndicationTargets:list<string>,
     *     commentsEnabled:bool,
     *     updatedAt:string,
     *     ownerOrganizationPublicId?:string
     * } $data
     */
    public function update(
        Publication $publication,
        array $data,
    ): void;

    public function schedule(
        string $publicId,
        string $scheduledAt,
        string $updatedAt,
    ): void;

    public function unschedule(
        string $publicId,
        string $updatedAt,
    ): void;

    public function publish(
        string $publicId,
        string $publishedAt,
        string $updatedAt,
    ): void;

    /**
     * Снимает публикацию и при необходимости сохраняет tombstone партнёра.
     * Операция вызывается внутри общей атомарной границы.
     */
    public function withdraw(
        string $publicId,
        string $siteKey,
        string $updatedAt,
        ?Publication $partnerVisiblePublication,
    ): void;

    /** @param list<string> $targets */
    public function setSyndicationTargets(
        string $publicId,
        array $targets,
        string $updatedAt,
    ): void;

    public function setCommentsEnabled(
        string $publicId,
        bool $enabled,
        string $updatedAt,
    ): void;

    public function assignOrganizationOwner(
        string $publicId,
        string $siteKey,
        string $ownerPublicId,
        string $updatedAt,
    ): void;
}
