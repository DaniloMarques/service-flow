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
        'owner_protected' => [403, ['Proprietário protegido', 'O proprietário da empresa não pode ser alterado nem desativado.'], ['Owner protected', 'The owner of the company cannot be changed or deactivated.']],
        'role_hierarchy_violation' => [403, ['Hierarquia de papéis', 'Seu papel não pode alterar este usuário.'], ['Role hierarchy', 'Your role cannot change this user.']],
        'invitation_role_not_allowed' => [403, ['Papel não permitido', 'Seu papel não pode convidar para este papel.'], ['Role not allowed', 'Your role cannot invite for this role.']],
        'field_forbidden' => [403, ['Campo não permitido', 'Seu papel não pode enviar este campo.'], ['Field not allowed', 'Your role cannot send this field.']],
        'document_not_found' => [404, ['Documento não cadastrado', 'Este cliente não tem documento cadastrado.'], ['Document not registered', 'This customer has no document registered.']],
        'not_found' => [404, ['Não encontrado', 'O recurso solicitado não foi encontrado.'], ['Not found', 'The requested resource was not found.']],
        'method_not_allowed' => [405, ['Método não permitido', 'Este método não é aceito neste recurso.'], ['Method not allowed', 'This method is not supported on this resource.']],
        'payload_too_large' => [413, ['Corpo grande demais', 'O corpo da requisição excede 1 MB.'], ['Payload too large', 'The request body exceeds 1 MB.']],
        'unsupported_media_type' => [415, ['Tipo de mídia não suportado', 'Envie o corpo como application/json.'], ['Unsupported media type', 'Send the body as application/json.']],
        'currency_locked' => [409, ['Moeda bloqueada', 'A moeda não pode mudar porque já existem valores registrados.'], ['Currency locked', 'The currency cannot change because amounts were already recorded.']],
        'user_already_member' => [409, ['Já é membro', 'Este e-mail já pertence a um usuário ativo da empresa.'], ['Already a member', 'This email already belongs to an active user of the company.']],
        'user_already_active' => [409, ['Usuário já ativo', 'O usuário já está ativo nesta empresa.'], ['User already active', 'The user is already active in this company.']],
        'invitation_already_accepted' => [409, ['Convite já aceito', 'Este convite já foi aceito.'], ['Invitation already accepted', 'This invitation was already accepted.']],
        'invitation_account_conflict' => [409, ['Não foi possível aceitar', 'Sua conta já está vinculada a outra empresa e esta versão permite uma.'], ['Could not accept', 'Your account is already linked to another company and this version allows one.']],
        'owner_cannot_be_deactivated' => [409, ['Proprietário não desativável', 'O proprietário da empresa não pode ser desativado.'], ['Owner cannot be deactivated', 'The owner of the company cannot be deactivated.']],
        'cannot_deactivate_self' => [409, ['Não é possível desativar a si mesmo', 'Você não pode desativar o seu próprio usuário.'], ['Cannot deactivate yourself', 'You cannot deactivate your own user.']],
        'technician_has_active_orders' => [409, ['Técnico com ordens ativas', 'Reatribua as ordens ativas do técnico antes desta ação.'], ['Technician with active orders', 'Reassign the active orders of the technician before this action.']],
        'customer_document_duplicate' => [409, ['Documento já cadastrado', 'Já existe um cliente com este documento.'], ['Document already registered', 'A customer with this document already exists.']],
        'customer_has_open_orders' => [409, ['Cliente com ordens em aberto', 'Conclua, feche ou cancele as ordens antes de arquivar o cliente.'], ['Customer with open orders', 'Complete, close or cancel the orders before archiving the customer.']],
        'customer_archived' => [409, ['Cliente arquivado', 'Cliente arquivado não pode ser alterado.'], ['Customer archived', 'An archived customer cannot be changed.']],
        'customer_already_archived' => [409, ['Cliente já arquivado', 'Este cliente já está arquivado.'], ['Customer already archived', 'This customer is already archived.']],
        'asset_serial_duplicate' => [409, ['Número de série duplicado', 'Já existe um equipamento deste cliente com este número de série.'], ['Duplicate serial number', 'This customer already has equipment with this serial number.']],
        'service_category_name_taken' => [409, ['Nome já existe', 'Já existe uma categoria com este nome.'], ['Name already exists', 'A category with this name already exists.']],
        'service_category_has_active_services' => [409, ['Categoria com serviços ativos', 'Arquive ou inative os serviços da categoria antes de arquivá-la.'], ['Category with active services', 'Archive or deactivate the services of the category before archiving it.']],
        'service_category_archived' => [409, ['Categoria arquivada', 'Categoria arquivada não pode ser alterada nem usada.'], ['Category archived', 'An archived category cannot be changed or used.']],
        'service_name_taken' => [409, ['Nome já existe', 'Já existe um serviço com este nome.'], ['Name already exists', 'A service with this name already exists.']],
        'service_archived' => [409, ['Serviço arquivado', 'Serviço arquivado não pode ser alterado.'], ['Service archived', 'An archived service cannot be changed.']],
        'technician_profile_exists' => [409, ['Perfil já existe', 'Este usuário já tem perfil de técnico.'], ['Profile already exists', 'This user already has a technician profile.']],
        'technician_already_inactive' => [409, ['Técnico já inativo', 'O técnico já está inativo.'], ['Technician already inactive', 'The technician is already inactive.']],
        'technician_already_active' => [409, ['Técnico já ativo', 'O técnico já está ativo.'], ['Technician already active', 'The technician is already active.']],
        'technician_role_mismatch' => [409, ['Usuário não é técnico', 'O usuário deste perfil não tem mais o papel de técnico. Volte o papel para Técnico antes de reativar.'], ['User is not a technician', 'The user of this profile no longer has the technician role. Change the role back to Technician before reactivating.']],
        'technician_archived' => [409, ['Técnico arquivado', 'Técnico arquivado não pode ser alterado.'], ['Technician archived', 'An archived technician cannot be changed.']],
        'work_order_locked' => [409, ['Ordem travada', 'Ordem fechada ou cancelada é somente leitura.'], ['Order locked', 'A closed or cancelled order is read only.']],
        'attachment_not_pending' => [409, ['Anexo não pendente', 'Este anexo já foi confirmado ou decidido.'], ['Attachment not pending', 'This attachment was already confirmed or decided.']],
        'invalid_status_transition' => [409, ['Transição inválida', 'A ordem não está mais no status que você viu, ou esta ação não é permitida a partir dele. Recarregue a ordem.'], ['Invalid transition', 'The order is no longer in the status you saw, or this action is not allowed from it. Reload the order.']],
        'action_not_allowed_in_status' => [409, ['Ação não permitida neste status', 'Esta ação não é permitida no status atual da ordem.'], ['Action not allowed in this status', 'This action is not allowed in the current status of the order.']],
        'field_not_editable' => [409, ['Campo não editável', 'Um ou mais campos não podem ser alterados no status atual da ordem.'], ['Field not editable', 'One or more fields cannot be changed in the current status of the order.']],
        'invitation_invalid' => [410, ['Convite inválido', 'Este convite não é mais válido. Peça um novo convite.'], ['Invalid invitation', 'This invitation is no longer valid. Ask for a new one.']],
        'csrf_token_mismatch' => [419, ['Token CSRF inválido', 'O token CSRF está ausente ou expirou.'], ['Invalid CSRF token', 'The CSRF token is missing or expired.']],
        'validation_failed' => [422, ['Dados inválidos', 'Um ou mais campos são inválidos.'], ['Invalid data', 'One or more fields are invalid.']],
        'invalid_credentials' => [422, ['Credenciais inválidas', 'E-mail ou senha inválidos.'], ['Invalid credentials', 'Invalid email or password.']],
        'reset_token_invalid' => [422, ['Link inválido', 'O link de redefinição expirou ou já foi usado. Peça um novo.'], ['Invalid link', 'The reset link has expired or was already used. Request a new one.']],
        'idempotency_key_reuse' => [422, ['Chave de idempotência reutilizada', 'Esta chave já foi usada com outro conteúdo.'], ['Idempotency key reused', 'This key was already used with other content.']],
        'idempotency_key_required' => [422, ['Chave de idempotência obrigatória', 'Envie o cabeçalho Idempotency-Key.'], ['Idempotency key required', 'Send the Idempotency-Key header.']],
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
        'upload_invalid' => ['O envio expirou ou o arquivo não confere com o tipo declarado.', 'The upload expired or the file does not match the declared type.'],
        'document_invalid' => ['O documento informado é inválido.', 'The document is invalid.'],
        'document_type_mismatch' => ['O tipo do documento não corresponde ao tipo do cliente (CPF para pessoa física, CNPJ para pessoa jurídica).', 'The document does not match the type of customer (CPF for a person, CNPJ for a business).'],
        'contact_required' => ['Informe e-mail ou telefone.', 'Enter an email or a phone number.'],
        'primary_required' => ['Marque outro contato como principal em vez de desmarcar este.', 'Mark another contact as primary instead of unmarking this one.'],
        'primary_replacement_required' => ['Escolha outro contato como principal.', 'Choose another contact as primary.'],
        'invalid_reference' => ['A referência informada não existe ou não pode ser usada.', 'The reference does not exist or cannot be used.'],
        'reference_inactive' => ['A referência está inativa ou arquivada e não pode ser usada.', 'The reference is inactive or archived and cannot be used.'],
        'date_in_past' => ['A data não pode estar mais de 5 minutos no passado.', 'The date cannot be more than 5 minutes in the past.'],
        'date_before_created' => ['O prazo não pode ser anterior à criação da ordem.', 'The deadline cannot be before the order was created.'],
        'duplicate' => ['Este valor está repetido.', 'This value is repeated.'],
        'extension_mismatch' => ['A extensão do arquivo não corresponde ao tipo informado.', 'The file extension does not match the declared type.'],
        'limit_reached' => ['O limite foi atingido.', 'The limit was reached.'],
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
