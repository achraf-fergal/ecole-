<?php

namespace App\Services\Learning;

use App\Models\Certificate;
use App\Support\CertificateLocale;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use RuntimeException;
use Throwable;

class CourseCertificatePdfService
{
    public function contents(Certificate $certificate): string
    {
        $path = $this->relativePath($certificate);
        $disk = $this->disk();
        $diskName = (string) config('filesystems.certificate_disk', 'private');

        try {
            if ($disk->exists($path)) {
                $cachedContents = $disk->get($path);
                $cachedSize = $disk->size($path);
                if (is_string($cachedContents) && str_starts_with($cachedContents, '%PDF-')
                    && is_numeric($cachedSize) && (int) $cachedSize > 0) {
                    return $cachedContents;
                }
            }

            $pdf = $this->generate($certificate);
            if ($pdf === '' || ! str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException('The generated certificate PDF is empty or invalid.');
            }
            if ($disk->put($path, $pdf) !== true || ! $disk->exists($path)) {
                throw new RuntimeException('The certificate PDF could not be stored.');
            }
            $storedSize = $disk->size($path);
            if (! is_numeric($storedSize) || (int) $storedSize <= 0) {
                throw new RuntimeException('The stored certificate PDF is empty or invalid.');
            }

            $contents = $disk->get($path);
            if (! is_string($contents) || $contents === '' || ! str_starts_with($contents, '%PDF-')) {
                throw new RuntimeException('The stored certificate PDF is empty or invalid.');
            }

            return $contents;
        } catch (Throwable $exception) {
            Log::error('Certificate PDF generation or storage failed.', [
                'certificate_id' => $certificate->id,
                'disk' => $diskName,
                'exception' => $exception::class,
            ]);

            throw new RuntimeException('The certificate PDF is temporarily unavailable.', previous: $exception);
        }
    }

    public function relativePath(Certificate $certificate): string
    {
        $legacyVersion = (string) config('certificates.legacy_template_version', 'v1');
        $version = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($certificate->template_version_snapshot ?: $legacyVersion)) ?: $legacyVersion;
        $locale = CertificateLocale::normalize($certificate->locale_snapshot);
        // Older cached French and Arabic PDFs may contain a QR URL without the
        // matching locale. Keep legacy templates, but regenerate those artifacts.
        $localePath = $locale === 'en' ? '' : 'qr-locale-v1/'.$locale.'/';

        return 'certificates/'.$version.'/'.$localePath.$certificate->id.'.pdf';
    }

    public function disk(): FilesystemAdapter
    {
        return Storage::disk(config('filesystems.certificate_disk', 'private'));
    }

    public function verificationUrl(Certificate $certificate): string
    {
        return CertificateLocale::verificationUrl(
            (string) config('app.frontend_url'),
            $certificate->verification_token,
            $certificate->locale_snapshot,
        );
    }

    private function generate(Certificate $certificate): string
    {
        $locale = CertificateLocale::normalize($certificate->locale_snapshot);
        $verifyUrl = $this->verificationUrl($certificate);
        $qrOptions = new QROptions([
            'outputType' => QROutputInterface::MARKUP_SVG,
            'outputBase64' => true,
            'scale' => 5,
        ]);
        $qrCode = (new QRCode($qrOptions))->render($verifyUrl);
        $logo = $this->centerLogoDataUri($certificate->center_logo_url_snapshot);
        $arabic = $locale === 'ar';
        $labels = match ($locale) {
            'fr' => [
                'award' => 'Certificat de réussite', 'awarded_to' => 'est décerné à',
                'completion' => 'pour avoir terminé avec succès le cours', 'issued' => 'Délivré le',
                'number' => 'Numéro du certificat', 'verify' => 'Vérifier ce certificat',
                'signatory' => 'Signature autorisée',
            ],
            'ar' => [
                'award' => 'شهادة إتمام', 'awarded_to' => 'تُمنح هذه الشهادة إلى',
                'completion' => 'لإتمام الدورة بنجاح', 'issued' => 'تاريخ الإصدار',
                'number' => 'رقم الشهادة', 'verify' => 'تحقق من الشهادة',
                'signatory' => 'الموقّع المعتمد',
            ],
            default => [
                'award' => 'Certificate of Achievement', 'awarded_to' => 'This certificate is awarded to',
                'completion' => 'for successfully completing the course', 'issued' => 'Issued',
                'number' => 'Certificate number', 'verify' => 'Verify this certificate',
                'signatory' => 'Authorized signatory',
            ],
        };
        $direction = $arabic ? 'rtl' : 'ltr';
        $studentFontSize = mb_strlen($certificate->student_name_snapshot) > 64 ? 10 : (mb_strlen($certificate->student_name_snapshot) > 34 ? 14 : 25);
        $courseFontSize = mb_strlen($certificate->course_title_snapshot) > 90 ? 9 : (mb_strlen($certificate->course_title_snapshot) > 50 ? 12 : 18);
        $statement = $certificate->completion_statement_snapshot
            ?: ($arabic ? 'استوفى متطلبات الدورة والاختبار النهائي.' : ($locale === 'fr' ? 'Les exigences du cours et de l’examen final ont été satisfaites.' : 'Course requirements and final examination completed.'));
        $issueDate = $certificate->issued_at->locale($locale)->translatedFormat('j F Y');
        $template = config("certificates.templates.{$this->templateVersion($certificate)}")
            ?? config('certificates.templates.'.config('certificates.legacy_template_version', 'v1'));
        $html = view($template, compact(
            'certificate', 'direction', 'labels', 'locale', 'logo', 'qrCode', 'studentFontSize', 'courseFontSize', 'statement', 'issueDate'
        ))->render();

        $tempDir = storage_path('framework/cache/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'useSubstitutions' => true,
            'tempDir' => $tempDir,
        ]);
        $pdf->WriteHTML($html);

        return $pdf->Output('', 'S');
    }

    private function templateVersion(Certificate $certificate): string
    {
        $version = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($certificate->template_version_snapshot
            ?: config('certificates.legacy_template_version', 'v1')));

        return $version !== '' && config("certificates.templates.{$version}") ? $version : (string) config('certificates.legacy_template_version', 'v1');
    }

    private function centerLogoDataUri(?string $logoUrl): ?string
    {
        if (! $logoUrl) {
            return null;
        }

        $path = parse_url($logoUrl, PHP_URL_PATH);
        if (! is_string($path) || ! str_contains($path, '/storage/')) {
            return null;
        }
        $storageKey = ltrim(substr($path, strpos($path, '/storage/') + strlen('/storage/')), '/');
        if ($storageKey === '' || str_contains($storageKey, '..')) {
            return null;
        }
        $disk = Storage::disk('public');
        if (! $disk->exists($storageKey)) {
            return null;
        }
        $contents = $disk->get($storageKey);
        if (strlen($contents) > 1_000_000) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}
