<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DirectoryTags
{
    /**
     * @return array<string, array{label: string, options: array<string, string>}>
     */
    public static function options(): array
    {
        return [
            'service_types' => [
                'label' => 'Тип услуг',
                'options' => [
                    'beauty' => 'Красота и уход',
                    'health' => 'Здоровье и медицина',
                    'fitness' => 'Спорт и фитнес',
                    'education' => 'Обучение',
                    'auto' => 'Автоуслуги',
                    'home' => 'Дом и ремонт',
                    'pets' => 'Услуги для животных',
                    'photo_video' => 'Фото и видео',
                    'legal_finance' => 'Юридические и финансовые услуги',
                    'food' => 'Еда и кейтеринг',
                    'other' => 'Другое',
                ],
            ],
            'service_formats' => [
                'label' => 'Формат услуг',
                'options' => [
                    'at_location' => 'В филиале',
                    'online' => 'Онлайн',
                    'at_customer' => 'Выезд к клиенту',
                ],
            ],
            'audiences' => [
                'label' => 'Для кого',
                'options' => [
                    'women' => 'Для женщин',
                    'men' => 'Для мужчин',
                    'children' => 'Для детей',
                    'family' => 'Для всей семьи',
                    'business' => 'Для бизнеса',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $tags
     * @return array<string, list<string>>
     */
    public static function normalize(?array $tags): array
    {
        $normalized = [];
        foreach (self::options() as $key => $_category) {
            $values = $tags[$key] ?? [];
            $normalized[$key] = \is_array($values)
                ? array_values(array_filter($values, 'is_string'))
                : [];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, list<string>>
     *
     * @throws ValidationException
     */
    public static function validateFilters(array $query): array
    {
        $rules = ['filters' => ['sometimes', 'array:'.implode(',', array_keys(self::options()))]];
        foreach (self::options() as $key => $category) {
            $rules["filters.{$key}"] = ['sometimes', 'array'];
            $rules["filters.{$key}.*"] = ['string', Rule::in(array_keys($category['options']))];
        }

        $validated = Validator::make($query, $rules)->validate();

        return self::normalize($validated['filters'] ?? []);
    }

    /**
     * @param  array<string, list<string>>  $organizationTags
     * @param  array<string, list<string>>  $filters
     */
    public static function matches(array $organizationTags, array $filters): bool
    {
        foreach ($filters as $category => $selectedValues) {
            if ($selectedValues !== [] && array_intersect($selectedValues, $organizationTags[$category] ?? []) === []) {
                return false;
            }
        }

        return true;
    }
}
