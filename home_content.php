<?php

declare(strict_types=1);

const MCHOUSE_DEFAULT_HOMEPAGE_PHOTOS = [
    'couch_livingroom_bluerug(4-3).png',
    'couch_kitchen2(3-4).PNG',
    'secondfloor_hallway1(3-4).png',
];

const MCHOUSE_DEFAULT_WELCOME_PHOTOS = [
    'backyard_wildlife1(3-4).PNG',
    'outdoor_front_view2(3-4).PNG',
    'couch_countertop_kitchen1(4-3).PNG',
];

function getAvailableHomepagePhotos(): array
{
    $files = glob(__DIR__ . DIRECTORY_SEPARATOR . 'Images' . DIRECTORY_SEPARATOR . '*');
    if ($files === false) {
        throw new RuntimeException('Homepage photo directory could not be read.');
    }

    $supportedExtensions = ['gif', 'jpeg', 'jpg', 'png', 'webp'];
    $descriptions = [
        'livingroom1.png' => 'Living room with cozy seating space',
        'livingroom2.png' => 'Alternate view of the living room',
        'hallway1.png' => 'First floor hallway',
    ];
    $photos = [];
    foreach ($files as $path) {
        if (!is_file($path) || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $supportedExtensions, true)) {
            continue;
        }

        $filename = basename($path);
        $labelStem = preg_replace('/^admin-upload-[a-f0-9]{24}-/', '', pathinfo($filename, PATHINFO_FILENAME));
        $label = ucwords(str_replace(['_', '-'], ' ', $labelStem));
        $photos[] = [
            'filename' => $filename,
            'src' => 'Images/' . rawurlencode($filename),
            'label' => $label,
            'alt' => $descriptions[$filename] ?? $label,
        ];
    }

    $defaultOrder = array_flip(MCHOUSE_DEFAULT_HOMEPAGE_PHOTOS);
    usort($photos, static function (array $left, array $right) use ($defaultOrder): int {
        $leftOrder = $defaultOrder[$left['filename']] ?? PHP_INT_MAX;
        $rightOrder = $defaultOrder[$right['filename']] ?? PHP_INT_MAX;
        return $leftOrder === $rightOrder
            ? strnatcasecmp($left['filename'], $right['filename'])
            : $leftOrder <=> $rightOrder;
    });

    return $photos;
}

function homepagePhotoSettingsPath(): string
{
    return 'C:/xampp/private/mchouse_homepage_photos.json';
}

function carouselPhotoSettingsPath(string $carousel): string
{
    if ($carousel === 'home') {
        return homepagePhotoSettingsPath();
    }
    if ($carousel === 'welcome') {
        return 'C:/xampp/private/mchouse_welcome_photos.json';
    }

    throw new InvalidArgumentException('Choose a valid photo carousel.');
}

function defaultCarouselPhotos(string $carousel): array
{
    if ($carousel === 'home') {
        return MCHOUSE_DEFAULT_HOMEPAGE_PHOTOS;
    }
    if ($carousel === 'welcome') {
        return MCHOUSE_DEFAULT_WELCOME_PHOTOS;
    }

    throw new InvalidArgumentException('Choose a valid photo carousel.');
}

function getCarouselPhotoSettings(string $carousel): array
{
    $catalog = getAvailableHomepagePhotos();
    $photosByFilename = [];
    foreach ($catalog as $photo) {
        $photosByFilename[$photo['filename']] = $photo;
    }

    $settingsPath = carouselPhotoSettingsPath($carousel);
    if (!is_file($settingsPath)) {
        $selectedFilenames = defaultCarouselPhotos($carousel);
        $maxPhotos = max(1, count($catalog));
    } else {
        if (!is_readable($settingsPath)) {
            throw new RuntimeException('Carousel photo settings could not be read.');
        }
        $settings = json_decode((string) file_get_contents($settingsPath), true);
        if (!is_array($settings) || !isset($settings['photos']) || !is_array($settings['photos'])) {
            throw new RuntimeException('Carousel photo settings are invalid.');
        }
        $selectedFilenames = $settings['photos'];
        $maxPhotos = $settings['max_photos'] ?? max(1, count($catalog));
        if (!is_int($maxPhotos) || $maxPhotos < 1) {
            throw new RuntimeException('Carousel photo limit is invalid.');
        }
        $maxPhotos = min($maxPhotos, max(1, count($catalog)));
    }

    $selectedPhotos = [];
    foreach ($selectedFilenames as $filename) {
        if (!is_string($filename) || !isset($photosByFilename[$filename])) {
            throw new RuntimeException('Carousel photo settings contain an unavailable image.');
        }
        $selectedPhotos[] = $photosByFilename[$filename];
    }

    if (!$selectedPhotos) {
        foreach (defaultCarouselPhotos($carousel) as $filename) {
            if (isset($photosByFilename[$filename])) {
                $selectedPhotos[] = $photosByFilename[$filename];
            }
        }
    }

    return [
        'photos' => $selectedPhotos,
        'max_photos' => $maxPhotos,
    ];
}

function getHomepagePhotoSettings(): array
{
    return getCarouselPhotoSettings('home');
}

function getSelectedCarouselPhotos(string $carousel): array
{
    $settings = getCarouselPhotoSettings($carousel);
    return array_slice($settings['photos'], 0, $settings['max_photos']);
}

function getSelectedHomepagePhotos(): array
{
    return getSelectedCarouselPhotos('home');
}

function saveSelectedCarouselPhotos(string $carousel, array $filenames, int $maxPhotos): void
{
    $availableFilenames = array_column(getAvailableHomepagePhotos(), 'filename');
    if ($maxPhotos < 1 || $maxPhotos > count($availableFilenames)) {
        throw new InvalidArgumentException('Choose a maximum photo count within the available range.');
    }

    $selectedFilenames = [];
    foreach ($filenames as $filename) {
        if (!is_string($filename) || !in_array($filename, $availableFilenames, true) || in_array($filename, $selectedFilenames, true)) {
            throw new InvalidArgumentException('Choose photos from the available image library.');
        }
        $selectedFilenames[] = $filename;
    }

    if (!$selectedFilenames) {
        throw new InvalidArgumentException('Select at least one photo for the carousel.');
    }
    if (count($selectedFilenames) > $maxPhotos) {
        throw new InvalidArgumentException('Select no more photos than the carousel maximum.');
    }

    $settingsPath = carouselPhotoSettingsPath($carousel);
    $settingsDirectory = dirname($settingsPath);
    if (!is_dir($settingsDirectory) || !is_writable($settingsDirectory)) {
        throw new RuntimeException('Carousel photo settings directory is not writable.');
    }

    $temporaryPath = tempnam($settingsDirectory, '.carousel-photos-');
    if ($temporaryPath === false) {
        throw new RuntimeException('Temporary carousel photo settings file could not be created.');
    }

    $contents = json_encode([
        'photos' => $selectedFilenames,
        'max_photos' => $maxPhotos,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($contents === false || file_put_contents($temporaryPath, $contents . PHP_EOL, LOCK_EX) === false) {
        unlink($temporaryPath);
        throw new RuntimeException('Carousel photo settings could not be written.');
    }
    if (!rename($temporaryPath, $settingsPath)) {
        unlink($temporaryPath);
        throw new RuntimeException('Carousel photo settings could not be saved.');
    }
}

function saveSelectedHomepagePhotos(array $filenames, int $maxPhotos): void
{
    saveSelectedCarouselPhotos('home', $filenames, $maxPhotos);
}
