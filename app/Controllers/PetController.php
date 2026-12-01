<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;

final class PetController extends Controller
{
    public const SPECIES = ['Dog', 'Cat', 'Rabbit', 'Bird', 'Other'];
    public const MAX_IMAGE_BYTES = 5242880; // 5 MB
    private const ALLOWED_MIME_EXT = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    public function index(): void
    {
        [, $cid] = $this->requireCustomer();
        $s = $this->db->prepare('SELECT * FROM pet WHERE customer_id=? ORDER BY pet_name');
        $s->execute([$cid]);
        $this->render('pets/index', ['title' => 'My pets', 'pets' => $s->fetchAll()]);
    }

    public function create(): void
    {
        $this->requireCustomer();
        $this->render('pets/form', ['title' => 'Add a pet', 'pet' => [], 'errors' => [], 'action' => '/pets']);
    }

    public function store(): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();
        [$f, $errors] = $this->validated();
        [$uploadedUrl, $imgErr] = $this->validateUploadedImage();
        if ($imgErr !== null) {
            $errors['pet_image'] = $imgErr;
        }
        if ($errors) {
            http_response_code(422);
            $this->render('pets/form', ['title' => 'Add a pet', 'pet' => $f, 'errors' => $errors, 'action' => '/pets']);
            return;
        }

        $savedImageUrl = null;
        if ($uploadedUrl === true) {
            [$savedImageUrl, $saveErr] = $this->storeUploadedImage((int)$cid);
            if ($saveErr !== null) {
                http_response_code(422);
                $errors['pet_image'] = $saveErr;
                $this->render('pets/form', ['title' => 'Add a pet', 'pet' => $f, 'errors' => $errors, 'action' => '/pets']);
                return;
            }
        }

        try {
            $this->db->prepare('INSERT INTO pet (customer_id, pet_name, species, breed, sex, date_of_birth, weight_kg, color_markings, image_url, notes) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$cid, $f['pet_name'], $f['species'], $f['breed'], $f['sex'], $f['date_of_birth'], $f['weight_kg'], $f['color_markings'], $savedImageUrl, $f['notes']]);
        } catch (\Throwable $e) {
            if ($savedImageUrl !== null) {
                $this->deleteLocalPetImage($savedImageUrl);
            }
            throw $e;
        }

        Session::flash('success', $f['pet_name'] . ' was added.');
        $this->redirect('/pets');
    }

    public function edit(int $id): void
    {
        [, $cid] = $this->requireCustomer();
        $this->render('pets/form', ['title' => 'Edit pet', 'pet' => $this->owned($id, $cid), 'errors' => [], 'action' => "/pets/$id"]);
    }

    public function update(int $id): void
    {
        [, $cid] = $this->requireCustomer();
        CSRF::check();
        $existing = $this->owned($id, $cid); // 404 for missing or someone else's pet
        $oldImageUrl = isset($existing['image_url']) && is_string($existing['image_url']) && $existing['image_url'] !== ''
            ? $existing['image_url']
            : null;

        [$f, $errors] = $this->validated();
        [$hasNewUpload, $imgErr] = $this->validateUploadedImage();
        if ($imgErr !== null) {
            $errors['pet_image'] = $imgErr;
        }

        if ($errors) {
            http_response_code(422);
            $f['image_url'] = $oldImageUrl;
            $this->render('pets/form', ['title' => 'Edit pet', 'pet' => $f, 'errors' => $errors, 'action' => "/pets/$id"]);
            return;
        }

        $removeImage = ($this->post('remove_image') === '1');
        $nextImageUrl = $removeImage ? null : $oldImageUrl;
        $newlySavedUrl = null;

        if ($hasNewUpload === true) {
            [$newlySavedUrl, $saveErr] = $this->storeUploadedImage((int)$cid);
            if ($saveErr !== null) {
                http_response_code(422);
                $f['image_url'] = $oldImageUrl;
                $errors['pet_image'] = $saveErr;
                $this->render('pets/form', ['title' => 'Edit pet', 'pet' => $f, 'errors' => $errors, 'action' => "/pets/$id"]);
                return;
            }
            $nextImageUrl = $newlySavedUrl;
        }

        try {
            // ownership is enforced in the UPDATE itself as well
            $u = $this->db->prepare('UPDATE pet SET pet_name=?, species=?, breed=?, sex=?, date_of_birth=?, weight_kg=?, color_markings=?, image_url=?, notes=? WHERE pet_id=? AND customer_id=?');
            $u->execute([$f['pet_name'], $f['species'], $f['breed'], $f['sex'], $f['date_of_birth'], $f['weight_kg'], $f['color_markings'], $nextImageUrl, $f['notes'], $id, $cid]);
        } catch (\Throwable $e) {
            if ($newlySavedUrl !== null) {
                $this->deleteLocalPetImage($newlySavedUrl);
            }
            throw $e;
        }

        if ($oldImageUrl !== null && $oldImageUrl !== $nextImageUrl) {
            $this->deleteLocalPetImage($oldImageUrl);
        }

        Session::flash('success', 'Pet updated.');
        $this->redirect('/pets');
    }

    private function owned(int $id, int $cid): array
    {
        $s = $this->db->prepare('SELECT * FROM pet WHERE pet_id=? AND customer_id=?');
        $s->execute([$id, $cid]);
        return $s->fetch() ?: $this->notFound();
    }

    /**
     * Validate optional uploaded pet photo without moving it yet.
     *
     * @return array{0: bool, 1: ?string} [hasValidUpload, errorMessage]
     */
    private function validateUploadedImage(): array
    {
        if (!isset($_FILES['pet_image']) || !is_array($_FILES['pet_image'])) {
            return [false, null];
        }
        $file = $_FILES['pet_image'];
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            return [false, null];
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return [false, 'Image must be 5 MB or smaller.'];
        }
        if ($err !== UPLOAD_ERR_OK) {
            return [false, 'Unable to upload image. Please try again.'];
        }

        $tmpPath = (string)($file['tmp_name'] ?? '');
        $size = (int)($file['size'] ?? 0);
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return [false, 'Uploaded image file could not be read.'];
        }
        if ($size <= 0 || $size > self::MAX_IMAGE_BYTES) {
            return [false, 'Image must be 5 MB or smaller.'];
        }

        $mime = $this->detectImageMime($tmpPath);
        if ($mime === null || !isset(self::ALLOWED_MIME_EXT[$mime])) {
            return [false, 'Upload a JPG, PNG, WebP, or GIF image.'];
        }
        if (@getimagesize($tmpPath) === false) {
            return [false, 'The uploaded file is not a valid image.'];
        }

        return [true, null];
    }

    /**
     * Move validated uploaded pet photo to public/uploads/pets/.
     *
     * @return array{0: ?string, 1: ?string} [webUrl, errorMessage]
     */
    private function storeUploadedImage(int $customerId): array
    {
        $file = $_FILES['pet_image'] ?? [];
        $tmpPath = (string)($file['tmp_name'] ?? '');
        $mime = $this->detectImageMime($tmpPath);
        $ext = ($mime !== null && isset(self::ALLOWED_MIME_EXT[$mime])) ? self::ALLOWED_MIME_EXT[$mime] : null;
        if ($ext === null) {
            return [null, 'Upload a JPG, PNG, WebP, or GIF image.'];
        }

        $uploadDir = APP_ROOT . '/public/uploads/pets';
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
            return [null, 'Could not prepare pet image storage directory.'];
        }

        $filename = 'pet_' . $customerId . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $destPath = $uploadDir . '/' . $filename;

        $moved = is_uploaded_file($tmpPath)
            ? @move_uploaded_file($tmpPath, $destPath)
            : @copy($tmpPath, $destPath);

        if (!$moved) {
            return [null, 'Could not save uploaded pet image. Please try again.'];
        }

        return ['/uploads/pets/' . $filename, null];
    }

    private function detectImageMime(string $path): ?string
    {
        if ($path === '' || !is_file($path)) {
            return null;
        }
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $mime = @finfo_file($fi, $path);
                @finfo_close($fi);
                if (is_string($mime) && $mime !== '') {
                    return strtolower(trim($mime));
                }
            }
        }
        $info = @getimagesize($path);
        if (is_array($info) && !empty($info['mime'])) {
            return strtolower(trim((string)$info['mime']));
        }
        return null;
    }

    private function deleteLocalPetImage(string $webUrl): void
    {
        if (!str_starts_with($webUrl, '/uploads/pets/')) {
            return;
        }
        $base = basename($webUrl);
        if ($base === '' || $base === '.' || $base === '..') {
            return;
        }
        $fullPath = APP_ROOT . '/public/uploads/pets/' . $base;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    private function validated(): array
    {
        $f = [
            'pet_name' => $this->post('pet_name'),
            'species' => $this->post('species'),
            'breed' => $this->post('breed'),
            'sex' => $this->post('sex', 'unknown'),
            'date_of_birth' => $this->post('date_of_birth'),
            'weight_kg' => $this->post('weight_kg'),
            'color_markings' => $this->post('color_markings'),
            'notes' => $this->post('notes'),
        ];
        $e = [];
        if ($f['pet_name'] === '' || mb_strlen($f['pet_name']) > 100) $e['pet_name'] = 'Enter the pet\'s name (max 100 characters).';
        if (!in_array($f['species'], self::SPECIES, true)) $e['species'] = 'Choose a species.';
        if (mb_strlen($f['breed']) > 100) $e['breed'] = 'Maximum 100 characters.';
        if (!in_array($f['sex'], ['male', 'female', 'unknown'], true)) $e['sex'] = 'Choose a valid option.';
        if ($f['date_of_birth'] !== '') {
            $d = \DateTime::createFromFormat('Y-m-d', $f['date_of_birth']);
            if (!$d || $d->format('Y-m-d') !== $f['date_of_birth'] || $d > new \DateTime('today')) $e['date_of_birth'] = 'Enter a valid past date.';
        }
        if ($f['weight_kg'] !== '' && (!is_numeric($f['weight_kg']) || (float)$f['weight_kg'] <= 0 || (float)$f['weight_kg'] > 200)) $e['weight_kg'] = 'Enter a weight between 0 and 200 kg.';
        if (mb_strlen($f['color_markings']) > 255) $e['color_markings'] = 'Maximum 255 characters.';
        if (mb_strlen($f['notes']) > 2000) $e['notes'] = 'Maximum 2000 characters.';
        $n = fn($v) => $v === '' ? null : $v;
        foreach (['breed', 'date_of_birth', 'weight_kg', 'color_markings', 'notes'] as $k) {
            $f[$k] = $n($f[$k]);
        }
        return [$f, $e];
    }
}
