<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\Files\Attachments\FileSignature;
use App\Support\Http\ApiRequest;

/**
 * The body of `POST /work-orders/{id}/attachments` (CreateAttachmentRequest): the name for display, one of the four types, the declared size (1 byte to
 * 10 MB) and the visibility. The name never reaches the path of the object (BR-SEC-03), but it is shown and put in a download header, so a
 * hostile one is refused here: a path, a control or direction-override character, a name made of dots, or an extension that says another type than
 * the one declared (`virus.exe` as `image/jpeg`, `photo.jpg.exe`). The type is also checked against the bytes later, by the verification.
 */
class CreateAttachmentRequest extends ApiRequest
{
    /** The extensions each type may have (a name without an extension is fine: a photo taken by the camera of the phone has none). */
    public const EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg', 'jpe', 'jfif'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'application/pdf' => ['pdf'],
    ];

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'filename' => ['bail', 'required', 'string', 'max:255', function (string $attribute, mixed $value, callable $fail): void {
                if (! is_string($value) || self::unsafeName($value)) {
                    $fail('invalid_format');
                }
            }, function (string $attribute, mixed $value, callable $fail): void {
                $type = $this->input('content_type');
                if (is_string($value) && is_string($type) && ! self::extensionFits($value, $type)) {
                    $fail('extension_mismatch');
                }
            }],
            'content_type' => ['required', 'string', 'in:'.implode(',', FileSignature::ALLOWED_TYPES)],
            // A JSON integer, not the text "300" that the `integer` rule of Laravel also accepts: the contract says integer
            'size_bytes' => ['bail', 'required', 'integer', function (string $attribute, mixed $value, callable $fail): void {
                if (! is_int($value)) {
                    $fail('invalid_format');
                }
            }, 'min:1', 'max:'.FileSignature::MAX_BYTES],
            'visibility' => ['sometimes', 'string', 'in:internal,customer'],
        ];
    }

    /** A separator, a control character, a direction override, or a name that is only dots and blanks. */
    public static function unsafeName(string $name): bool
    {
        return preg_match('#[/\\\\\x00-\x1f\x7f\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}]#u', $name) === 1
            || trim($name, ". \t") === '';
    }

    public static function extensionFits(string $name, string $type): bool
    {
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === strlen($name) - 1) {
            return true;
        }

        return in_array(strtolower(substr($name, $dot + 1)), self::EXTENSIONS[$type] ?? [], true);
    }
}
