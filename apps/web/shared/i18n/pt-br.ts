// pt-BR texts. The keys are the seam for "en": a second file with the same shape. Plain sentences, no
// exclamation marks. Sentence case, buttons start with a verb.
export const m = {
  brand: "ServiceFlow",
  common: {
    optional: "(opcional)",
    allRequired:
      "Todos os campos são obrigatórios, exceto os marcados como opcionais.",
    retry: "Tentar novamente",
    goHome: "Ir para o início",
    backToLogin: "Voltar para o login",
    skipToContent: "Ir para o conteúdo",
  },
  validation: {
    emailRequired: "Informe o e-mail.",
    emailInvalid: "Informe um e-mail válido.",
    passwordRequired: "Informe a senha.",
    passwordTooShort: "A senha precisa ter pelo menos 12 caracteres.",
    passwordTooLong: "A senha pode ter no máximo 128 caracteres.",
    passwordMismatch: "As senhas não coincidem.",
    nameRequired: "Informe o nome.",
    nameTooShort: "O nome precisa ter pelo menos 2 caracteres.",
    nameTooLong: "O nome pode ter no máximo 150 caracteres.",
    companyRequired: "Informe o nome da empresa.",
    currentPasswordRequired: "Informe a senha atual.",
  },
  problems: {
    network: "Não foi possível conectar. Verifique a conexão e tente de novo.",
    unexpectedTitle: "Não foi possível concluir",
    unexpectedBody: "Tente de novo em instantes.",
    requestCode: "Código",
    rateLimitedTitle: "Muitas tentativas",
    lockedBody: "Por segurança, o acesso ficou bloqueado.",
    rateLimitedReady: "Você já pode tentar novamente.",
  },
  login: {
    title: "Entrar na sua conta",
    email: "E-mail",
    password: "Senha",
    remember: "Lembrar-me por 30 dias",
    submit: "Entrar",
    submitting: "Entrando...",
    forgot: "Esqueci minha senha",
    noAccount: "Ainda não tem conta?",
    signup: "Cadastrar empresa",
    invalidTitle: "E-mail ou senha inválidos",
    invalidBody: "Confira os dados e tente de novo.",
    expiredTitle: "Sua sessão terminou",
    expiredBody: "Entre novamente para voltar à página em que você estava.",
    revokedTitle: "Sua sessão foi encerrada",
    revokedBody:
      "Sua senha ou o seu acesso mudou em outro lugar. Entre novamente para continuar.",
    resetDoneTitle: "Senha alterada",
    resetDoneBody:
      "As outras sessões foram encerradas. Entre com a nova senha.",
  },
  signup: {
    title: "Criar conta da sua empresa",
    company: "Nome da empresa",
    name: "Seu nome",
    email: "E-mail",
    password: "Senha",
    passwordHint: "Mínimo de 12 caracteres.",
    submit: "Criar minha empresa",
    submitting: "Criando...",
    haveAccount: "Já tem conta?",
    login: "Entrar",
  },
  forgot: {
    title: "Recuperar senha",
    intro: "Enviaremos um link válido por 1 hora.",
    email: "E-mail",
    submit: "Enviar link",
    submitting: "Enviando...",
    doneTitle: "Verifique seu e-mail",
    doneBody:
      "Se houver uma conta com esse e-mail, o link chegará em instantes.",
  },
  reset: {
    title: "Definir nova senha",
    password: "Nova senha",
    confirm: "Repetir senha",
    passwordHint: "Mínimo de 12 caracteres.",
    submit: "Salvar nova senha",
    submitting: "Salvando...",
    invalidTitle: "Este link não vale mais",
    invalidBody: "O link expirou ou já foi usado. Peça um novo.",
    requestNew: "Pedir novo link",
    missingEmailTitle: "Link incompleto",
    missingEmailBody:
      "O endereço não traz o e-mail da conta. Abra o link do e-mail de novo ou peça um novo.",
  },
  shell: {
    mainNav: "Navegação principal",
    menu: "Menu",
    closeMenu: "Fechar menu",
    userMenu: "Menu da conta",
    profile: "Meu perfil",
    logout: "Sair",
    loggingOut: "Saindo...",
    logoutFailed: "Não foi possível sair. Tente de novo.",
    company: "Empresa",
    groups: {
      operation: "Operação",
      registers: "Cadastros",
      settings: "Configurações",
    },
    bottomBar: "Navegação do técnico",
  },
  nav: {
    dashboard: "Painel",
    summary: "Resumo",
    workOrders: "Ordens",
    board: "Quadro",
    myWork: "Minhas ordens",
    customers: "Clientes",
    services: "Serviços",
    technicians: "Técnicos",
    users: "Usuários",
    company: "Empresa",
    profile: "Perfil",
  },
  roles: {
    owner: "Proprietário",
    administrator: "Administrador",
    dispatcher: "Despachante",
    technician: "Técnico",
    customer: "Cliente",
  } as Record<string, string>,
  home: {
    dashboardTitle: "Painel",
    myWorkTitle: "Minhas ordens",
    placeholderTitle: "Esta tela ainda não existe",
    placeholderBody:
      "Ela chega com as próximas fases do projeto. Por enquanto, só a entrada, o perfil e a navegação estão prontos.",
    serverStatus: "Estado do servidor",
  },
  account: {
    title: "Meu perfil",
    dataTitle: "Dados",
    passwordTitle: "Senha",
    name: "Nome",
    email: "E-mail",
    role: "Papel",
    save: "Salvar",
    saving: "Salvando...",
    saved: "Dados salvos",
    currentPassword: "Senha atual",
    newPassword: "Nova senha",
    newPasswordHint: "Mínimo de 12 caracteres.",
    otherSessions: "As outras sessões serão encerradas.",
    changePassword: "Alterar senha",
    changing: "Alterando...",
    passwordChanged: "Senha alterada",
    logout: "Sair",
  },
  session: {
    warningTitle: "Sua sessão vai terminar",
    idleBody:
      "A sessão termina em 2 minutos. Continue conectado para não perder o que você está fazendo.",
    absoluteBody:
      "A sessão termina em 2 minutos por limite de tempo. Salve o que está fazendo e entre novamente.",
    keepAlive: "Continuar conectado",
    keepingAlive: "Renovando...",
    understood: "Entendi",
    keepAliveFailed: "Não foi possível renovar a sessão. Tente de novo.",
  },
  errors: {
    notFoundTitle: "Página não encontrada",
    notFoundBody: "Ela não existe ou não está disponível para você.",
    forbiddenTitle: "Sem permissão",
    forbiddenBody: "Se precisar, fale com um administrador da empresa.",
    unexpectedTitle: "Não foi possível carregar",
    unexpectedBody: "Tente de novo.",
    unavailableTitle: "O serviço está indisponível",
    unavailableBody:
      "Não foi possível falar com o servidor agora. Tente de novo em instantes.",
  },
};

/** "N segundos" up to a minute, then minutes (wireframes 2.2). */
export function formatWait(totalSeconds: number): string {
  const seconds = Math.max(1, Math.ceil(totalSeconds));
  if (seconds < 60)
    return `${seconds} ${seconds === 1 ? "segundo" : "segundos"}`;
  const minutes = Math.ceil(seconds / 60);
  return `${minutes} ${minutes === 1 ? "minuto" : "minutos"}`;
}
