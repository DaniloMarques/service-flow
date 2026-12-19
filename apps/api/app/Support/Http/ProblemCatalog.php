<?php

namespace App\Support\Http;

/**
 * Stable problem codes with their HTTP status and texts (api/conventions.md 3.2 and 3.4). The client decides by
 * `code`; title and detail are only a readable fallback in pt-BR or en (Accept-Language).
 */
final class ProblemCatalog
{
    /**
     * code => [status, [pt-BR title, pt-BR detail], [en title, en detail]]
     *
     * @var array<string, array{0: int, 1: array{0: string, 1: string}, 2: array{0: string, 1: string}}>
     */
    private const PROBLEMS = [
        'unauthenticated' => [401, ['Não autenticado', 'É preciso entrar para continuar.'], ['Not authenticated', 'Sign in to continue.']],
        'session_expired' => [401, ['Sessão expirada', 'Sua sessão terminou. Entre novamente.'], ['Session expired', 'Your session has ended. Sign in again.']],
        'session_revoked' => [401, ['Sessão encerrada', 'Sua sessão foi encerrada. Entre novamente.'], ['Session ended', 'Your session was ended. Sign in again.']],
        'forbidden' => [403, ['Sem permissão', 'Seu papel não tem permissão para esta ação.'], ['Forbidden', 'Your role cannot perform this action.']],
        'not_found' => [404, ['Não encontrado', 'O recurso solicitado não foi encontrado.'], ['Not found', 'The requested resource was not found.']],
        'method_not_allowed' => [405, ['Método não permitido', 'Este método não é aceito neste recurso.'], ['Method not allowed', 'This method is not supported on this resource.']],
        'payload_too_large' => [413, ['Corpo grande demais', 'O corpo da requisição excede 1 MB.'], ['Payload too large', 'The request body exceeds 1 MB.']],
        'unsupported_media_type' => [415, ['Tipo de mídia não suportado', 'Envie o corpo como application/json.'], ['Unsupported media type', 'Send the body as application/json.']],
        'csrf_token_mismatch' => [419, ['Token CSRF inválido', 'O token CSRF está ausente ou expirou.'], ['Invalid CSRF token', 'The CSRF token is missing or expired.']],
        'validation_failed' => [422, ['Dados inválidos', 'Um ou mais campos são inválidos.'], ['Invalid data', 'One or more fields are invalid.']],
        'invalid_credentials' => [422, ['Credenciais inválidas', 'E-mail ou senha inválidos.'], ['Invalid credentials', 'Invalid email or password.']],
        'reset_token_invalid' => [422, ['Link inválido', 'O link de redefinição expirou ou já foi usado. Peça um novo.'], ['Invalid link', 'The reset link has expired or was already used. Request a new one.']],
        'rate_limited' => [429, ['Muitas requisições', 'Limite excedido. Tente novamente em instantes.'], ['Too many requests', 'Rate limit exceeded. Try again shortly.']],
        'internal_error' => [500, ['Erro interno', 'Ocorreu um erro inesperado. Informe o código da requisição ao suporte.'], ['Internal error', 'An unexpected error occurred. Quote the request id to support.']],
        'service_unavailable' => [503, ['Serviço indisponível', 'O serviço está temporariamente indisponível.'], ['Service unavailable', 'The service is temporarily unavailable.']],
    ];

    /**
     * code => [pt-BR message, en message] for the field errors of a 422 (conventions.md 3.5).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const FIELDS = [
        'required' => ['Este campo é obrigatório.', 'This field is required.'],
        'invalid_format' => ['O formato deste campo é inválido.', 'The format of this field is invalid.'],
        'invalid_choice' => ['O valor informado não é permitido.', 'The value is not allowed.'],
        'too_short' => ['O valor é curto demais.', 'The value is too short.'],
        'too_long' => ['O valor é longo demais.', 'The value is too long.'],
        'out_of_range' => ['O valor está fora da faixa permitida.', 'The value is out of range.'],
        'email_invalid' => ['Informe um e-mail válido.', 'Enter a valid email address.'],
        'email_taken' => ['Este e-mail já está em uso.', 'This email is already in use.'],
        'password_too_short' => ['A senha precisa ter pelo menos 12 caracteres.', 'The password must have at least 12 characters.'],
        'password_too_common' => ['Esta senha é comum demais. Escolha outra.', 'This password is too common. Choose another.'],
        'password_compromised' => ['Esta senha apareceu em vazamentos conhecidos. Escolha outra.', 'This password appeared in known leaks. Choose another.'],
        'current_password_invalid' => ['A senha atual está incorreta.', 'The current password is incorrect.'],
        'field_not_allowed' => ['Este campo não pode ser enviado.', 'This field cannot be sent.'],
    ];

    public static function status(string $code): int
    {
        return self::PROBLEMS[$code][0] ?? 500;
    }

    /**
     * @return array{0: string, 1: string} title and detail
     */
    public static function texts(string $code, string $locale): array
    {
        $entry = self::PROBLEMS[$code] ?? self::PROBLEMS['internal_error'];

        return $locale === 'en' ? $entry[2] : $entry[1];
    }

    public static function fieldMessage(string $code, string $locale): string
    {
        $entry = self::FIELDS[$code] ?? self::FIELDS['invalid_format'];

        return $locale === 'en' ? $entry[1] : $entry[0];
    }

    public static function isFieldCode(string $code): bool
    {
        return isset(self::FIELDS[$code]);
    }
}
