import { apiFetch } from '../api'
import { isValidLocalPassword } from '../utils/passwordPolicy'
import React, { useEffect, useState } from 'react'
import { Landmark, Lock, User, ArrowRight, KeyRound, UserPlus, Eye, EyeOff, LoaderCircle } from 'lucide-react'

export default function LoginView({ onLoginSuccess, ssoError }) {
  const [resetToken] = useState(() => new URLSearchParams(window.location.search).get('password_reset') || '')
  const [tab, setTab] = useState(() => resetToken ? 'reset-password' : 'login')
  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [regNombres, setRegNombres] = useState('')
  const [regApellidos, setRegApellidos] = useState('')
  const [regIdentificacion, setRegIdentificacion] = useState('')
  const [regCorreo, setRegCorreo] = useState('')
  const [regTelefono, setRegTelefono] = useState('')
  const [regUsername, setRegUsername] = useState('')
  const [regPassword, setRegPassword] = useState('')
  const [recoveryEmail, setRecoveryEmail] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [successMsg, setSuccessMsg] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [showLoginPassword, setShowLoginPassword] = useState(false)
  const [showRegisterPassword, setShowRegisterPassword] = useState(false)
  const [showNewPassword, setShowNewPassword] = useState(false)

  useEffect(() => {
    if (resetToken) {
      window.history.replaceState({}, '', window.location.pathname)
    }
  }, [resetToken])

  const clearFeedback = () => {
    setError('')
    setSuccessMsg('')
    setFieldErrors({})
  }

  const validateLogin = () => {
    const errors = {}
    if (!username.trim()) errors.username = 'Ingresa tu usuario.'
    if (!password) errors.password = 'Ingresa tu contraseña.'
    setFieldErrors(errors)
    return Object.keys(errors).length === 0
  }

  const validateRegistration = () => {
    const errors = {}
    if (regNombres.trim().length < 2) errors.nombres = 'Ingresa tus nombres.'
    if (regApellidos.trim().length < 2) errors.apellidos = 'Ingresa tus apellidos.'
    if (!/^\d{10}$/.test(regIdentificacion)) errors.identificacion = 'Ingresa una identificación de 10 dígitos.'
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(regCorreo)) errors.correo = 'Ingresa un correo electrónico válido.'
    if (regTelefono && !/^\d{7,10}$/.test(regTelefono)) errors.telefono = 'Ingresa un teléfono de 7 a 10 dígitos.'
    if (!/^[a-zA-Z0-9._-]{4,30}$/.test(regUsername)) errors.username = 'Usa entre 4 y 30 caracteres: letras, números, punto, guion o guion bajo.'
    if (!isValidLocalPassword(regPassword)) errors.password = 'Usa al menos 12 caracteres y máximo 72 bytes.'
    setFieldErrors(errors)
    return Object.keys(errors).length === 0
  }

  const handleLogin = async (event) => {
    event.preventDefault()
    clearFeedback()
    if (!validateLogin()) return
    setLoading(true)

    try {
      const res = await apiFetch('/api/v1/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ username, password }),
      })
      const data = await res.json().catch(() => null)
      if (!res.ok || !data?.success) throw new Error(data?.message || 'Error al iniciar sesión.')
      onLoginSuccess?.(data.data.user)
    } catch (err) {
      setError(err.message || 'Error de conexión con el servidor.')
    } finally {
      setLoading(false)
    }
  }

  const handleRegister = async (event) => {
    event.preventDefault()
    clearFeedback()
    if (!validateRegistration()) return
    setLoading(true)

    try {
      const res = await apiFetch('/api/v1/auth/registro', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          nombres: regNombres,
          apellidos: regApellidos,
          identificacion: regIdentificacion,
          correo: regCorreo,
          telefono: regTelefono,
          username: regUsername,
          password: regPassword,
        }),
      })
      const data = await res.json().catch(() => null)
      if (!res.ok || !data?.success) throw new Error(data?.message || 'Error al registrar el usuario.')
      setSuccessMsg('¡Usuario y cuenta bancaria creados con éxito! Ingresando...')
      setTimeout(() => onLoginSuccess?.(data.data.user), 700)
    } catch (err) {
      setError(err.message || 'Error al procesar el registro.')
    } finally {
      setLoading(false)
    }
  }

  const requestRecovery = async (event, purpose) => {
    event.preventDefault()
    clearFeedback()
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(recoveryEmail)) {
      setFieldErrors({ email: 'Ingresa un correo electrónico válido.' })
      return
    }

    setLoading(true)
    try {
      const endpoint = purpose === 'username' ? 'username' : 'password'
      const response = await apiFetch(`/api/v1/auth/recovery/${endpoint}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email: recoveryEmail }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || !result?.success) {
        throw new Error(result?.message || 'No se pudo procesar la solicitud.')
      }
      setSuccessMsg(result.message)
    } catch (err) {
      setError(err.message || 'No se pudo conectar con el servidor.')
    } finally {
      setLoading(false)
    }
  }

  const handlePasswordReset = async (event) => {
    event.preventDefault()
    clearFeedback()
    const errors = {}
    if (!resetToken) errors.resetToken = 'El enlace de recuperación no es válido.'
    if (!isValidLocalPassword(newPassword)) {
      errors.newPassword = 'Usa al menos 12 caracteres y máximo 72 bytes.'
    }
    if (newPassword !== confirmPassword) errors.confirmPassword = 'Las contraseñas no coinciden.'
    if (Object.keys(errors).length) {
      setFieldErrors(errors)
      return
    }

    setLoading(true)
    try {
      const response = await apiFetch('/api/v1/auth/recovery/password/reset', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ token: resetToken, password: newPassword }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || !result?.success) {
        throw new Error(result?.message || 'No se pudo restablecer la contraseña.')
      }
      setTab('login')
      setPassword('')
      setNewPassword('')
      setConfirmPassword('')
      setSuccessMsg(result.message)
    } catch (err) {
      setError(err.message || 'No se pudo conectar con el servidor.')
    } finally {
      setLoading(false)
    }
  }

  const changeTab = (nextTab) => {
    if (loading) return
    setTab(nextTab)
    clearFeedback()
  }

  const fieldMessage = (name) => fieldErrors[name]
    ? <span className="field-error" id={`${name}-error`}>{fieldErrors[name]}</span>
    : null

  return (
    <main className="login-page">
      <section className="login-card" aria-labelledby="login-title">
        <header className="login-header">
          <div className="brand-mark large" aria-hidden="true"><Landmark size={26} /></div>
          <h1 id="login-title">Nexo<span>Bank</span></h1>
          <p>Accede a tu banca digital</p>
        </header>

        {(tab === 'login' || tab === 'register') && <div className="auth-tabs" role="tablist" aria-label="Opciones de acceso">
          <button type="button" role="tab" id="login-tab" aria-controls="login-panel" aria-selected={tab === 'login'}
            className={`auth-tab ${tab === 'login' ? 'active' : ''}`} onClick={() => changeTab('login')} disabled={loading}>
            Iniciar sesión
          </button>
          <button type="button" role="tab" id="register-tab" aria-controls="register-panel" aria-selected={tab === 'register'}
            className={`auth-tab ${tab === 'register' ? 'active' : ''}`} onClick={() => changeTab('register')} disabled={loading}>
            <UserPlus size={16} /> Crear usuario
          </button>
        </div>}

        {error && <div className="login-alert error" role="alert">{error}</div>}
        {successMsg && <div className="login-alert success" role="status">{successMsg}</div>}

        {tab === 'login' ? (
          <div role="tabpanel" id="login-panel" aria-labelledby="login-tab">
            {ssoError && <p role="alert" className="login-alert error">No se pudo validar el acceso con Keycloak.</p>}
              <button type="button" className="btn-keycloak-sso" disabled={loading || !import.meta.env.VITE_KEYCLOAK_URL} onClick={() => window.location.assign("/?sso=1")}>
                <KeyRound size={18} />
                <span>Continuar con <strong>Keycloak SSO</strong></span>
              </button>
            <div className="divider-text"><span>Ingresa con tu usuario</span></div>

            <form onSubmit={handleLogin} className="login-form" noValidate>
              <div className="form-group">
                <label htmlFor="login-username">Usuario</label>
                <div className={`input-with-icon ${fieldErrors.username ? 'invalid' : ''}`}>
                  <User size={18} aria-hidden="true" />
                  <input id="login-username" name="username" type="text" autoComplete="username"
                    placeholder="Tu usuario" value={username}
                    onChange={(event) => setUsername(event.target.value)}
                    aria-invalid={Boolean(fieldErrors.username)} aria-describedby={fieldErrors.username ? 'username-error' : undefined} />
                </div>
                {fieldMessage('username')}
              </div>

              <div className="form-group">
                <label htmlFor="login-password">Contraseña</label>
                <div className={`input-with-icon password-input ${fieldErrors.password ? 'invalid' : ''}`}>
                  <Lock size={18} aria-hidden="true" />
                  <input id="login-password" name="password" type={showLoginPassword ? 'text' : 'password'}
                    autoComplete="current-password" placeholder="Tu contraseña" value={password}
                    onChange={(event) => setPassword(event.target.value)}
                    aria-invalid={Boolean(fieldErrors.password)} aria-describedby={fieldErrors.password ? 'password-error' : undefined} />
                  <button type="button" className="password-toggle" onClick={() => setShowLoginPassword((value) => !value)}
                    aria-label={showLoginPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'}>
                    {showLoginPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                  </button>
                </div>
                {fieldMessage('password')}
              </div>

              <button type="submit" className="login-submit" disabled={loading}>
                {loading ? <><LoaderCircle className="spin" size={18} /> Verificando...</> : <>Ingresar a la plataforma <ArrowRight size={18} /></>}
              </button>
            </form>
          </div>
        ) : tab === 'register' ? (
          <form role="tabpanel" id="register-panel" aria-labelledby="register-tab" onSubmit={handleRegister}
            className="login-form register-form" noValidate>
            <div className="form-row">
              <div className="form-group">
                <label htmlFor="register-names">Nombres</label>
                <input id="register-names" type="text" autoComplete="given-name" placeholder="Ej. Juan Carlos"
                  value={regNombres} onChange={(event) => setRegNombres(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.nombres)} aria-describedby={fieldErrors.nombres ? 'nombres-error' : undefined} />
                {fieldMessage('nombres')}
              </div>
              <div className="form-group">
                <label htmlFor="register-surnames">Apellidos</label>
                <input id="register-surnames" type="text" autoComplete="family-name" placeholder="Ej. Pérez Gómez"
                  value={regApellidos} onChange={(event) => setRegApellidos(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.apellidos)} aria-describedby={fieldErrors.apellidos ? 'apellidos-error' : undefined} />
                {fieldMessage('apellidos')}
              </div>
            </div>

            <div className="form-row">
              <div className="form-group">
                <label htmlFor="register-id">Cédula / Identificación</label>
                <input id="register-id" type="text" inputMode="numeric" maxLength={10} pattern="[0-9]{10}"
                  placeholder="Ej. 0801234567" value={regIdentificacion}
                  onChange={(event) => setRegIdentificacion(event.target.value.replace(/\D/g, '').slice(0, 10))}
                  aria-invalid={Boolean(fieldErrors.identificacion)} aria-describedby={fieldErrors.identificacion ? 'identificacion-error' : undefined} />
                {fieldMessage('identificacion')}
              </div>
              <div className="form-group">
                <label htmlFor="register-phone">Teléfono <span>(opcional)</span></label>
                <input id="register-phone" type="tel" inputMode="tel" autoComplete="tel" maxLength={10}
                  placeholder="0991234567" value={regTelefono}
                  onChange={(event) => setRegTelefono(event.target.value.replace(/\D/g, '').slice(0, 10))}
                  aria-invalid={Boolean(fieldErrors.telefono)} aria-describedby={fieldErrors.telefono ? 'telefono-error' : undefined} />
                {fieldMessage('telefono')}
              </div>
            </div>

            <div className="form-group">
              <label htmlFor="register-email">Correo electrónico</label>
              <input id="register-email" type="email" autoComplete="email" placeholder="juan.perez@ejemplo.test"
                value={regCorreo} onChange={(event) => setRegCorreo(event.target.value)}
                aria-invalid={Boolean(fieldErrors.correo)} aria-describedby={fieldErrors.correo ? 'correo-error' : undefined} />
              {fieldMessage('correo')}
            </div>

            <div className="form-row">
              <div className="form-group">
                <label htmlFor="register-username">Usuario</label>
                <input id="register-username" type="text" autoComplete="username" maxLength={30}
                  placeholder="juan.perez" value={regUsername}
                  onChange={(event) => setRegUsername(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.username)} aria-describedby={fieldErrors.username ? 'username-error' : undefined} />
                {fieldMessage('username')}
              </div>
              <div className="form-group">
                <label htmlFor="register-password">Contraseña</label>
                <div className={`password-field ${fieldErrors.password ? 'invalid' : ''}`}>
                  <input id="register-password" type={showRegisterPassword ? 'text' : 'password'}
                    autoComplete="new-password"                     placeholder="12 caracteres o más" value={regPassword}
                    onChange={(event) => setRegPassword(event.target.value)}
                    aria-invalid={Boolean(fieldErrors.password)} aria-describedby={fieldErrors.password ? 'password-error' : 'password-help'} />
                  <button type="button" className="password-toggle" onClick={() => setShowRegisterPassword((value) => !value)}
                    aria-label={showRegisterPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'}>
                    {showRegisterPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                  </button>
                </div>
                <small id="password-help" className="field-help">Al menos 12 caracteres y máximo 72 bytes.</small>
                {fieldMessage('password')}
              </div>
            </div>

            <button type="submit" className="login-submit" disabled={loading}>
              {loading ? <><LoaderCircle className="spin" size={18} /> Creando cuenta...</> : <><UserPlus size={18} /> Crear usuario y abrir cuenta</>}
            </button>
          </form>
        ) : tab === 'forgot-username' || tab === 'forgot-password' ? (
          <section className="recovery-panel" aria-labelledby="recovery-title">
            <button type="button" className="recovery-back" onClick={() => { setTab('login'); clearFeedback() }}>
              ← Volver a iniciar sesión
            </button>
            <h2 id="recovery-title">{tab === 'forgot-username' ? 'Recuperar usuario' : 'Restablecer contraseña'}</h2>
            <p>
              {tab === 'forgot-username'
                ? 'Te enviaremos tu usuario al correo asociado a tu cuenta.'
                : 'Te enviaremos un enlace seguro para crear una contraseña nueva.'}
            </p>
            <p className="recovery-scope">
              Usa el correo de recuperación asociado a tu cuenta. Las cuentas SSO deben cambiar su contraseña desde Keycloak.
            </p>
            <form onSubmit={(event) => requestRecovery(event, tab === 'forgot-username' ? 'username' : 'password')}
              className="login-form" noValidate>
              <div className="form-group">
                <label htmlFor="recovery-email">Correo electrónico</label>
                <input id="recovery-email" type="email" autoComplete="email" placeholder="tu.correo@ejemplo.com"
                  value={recoveryEmail} onChange={(event) => setRecoveryEmail(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.email)}
                  aria-describedby={fieldErrors.email ? 'email-error' : undefined} />
                {fieldMessage('email')}
              </div>
              <button type="submit" className="login-submit" disabled={loading}>
                {loading
                  ? <><LoaderCircle className="spin" size={18} /> Enviando...</>
                  : 'Enviar instrucciones'}
              </button>
            </form>
          </section>
        ) : (
          <section className="recovery-panel" aria-labelledby="reset-title">
            <h2 id="reset-title">Crea una contraseña nueva</h2>
            <p>El enlace es de un solo uso y caduca a los 30 minutos.</p>
            {!resetToken && <p className="field-error" role="alert">Falta el enlace de recuperación. Solicita uno nuevo.</p>}
            <form onSubmit={handlePasswordReset} className="login-form" noValidate>
              <div className="form-group">
                <label htmlFor="new-password">Nueva contraseña</label>
                <div className="password-field">
                  <input id="new-password" type={showNewPassword ? 'text' : 'password'} autoComplete="new-password"
                    placeholder="12 caracteres o más" value={newPassword}
                    onChange={(event) => setNewPassword(event.target.value)}
                    aria-invalid={Boolean(fieldErrors.newPassword)}
                    aria-describedby={fieldErrors.newPassword ? 'new-password-error' : 'new-password-help'} />
                  <button type="button" className="password-toggle" aria-label={showNewPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'}
                    onClick={() => setShowNewPassword((value) => !value)}>
                    {showNewPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                  </button>
                </div>
                <small id="new-password-help" className="field-help">Al menos 12 caracteres y máximo 72 bytes.</small>
                {fieldErrors.newPassword && <span className="field-error" id="new-password-error">{fieldErrors.newPassword}</span>}
              </div>
              <div className="form-group">
                <label htmlFor="confirm-password">Confirma la contraseña</label>
                <input id="confirm-password" type={showNewPassword ? 'text' : 'password'} autoComplete="new-password"
                  value={confirmPassword} onChange={(event) => setConfirmPassword(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.confirmPassword)}
                  aria-describedby={fieldErrors.confirmPassword ? 'confirm-password-error' : undefined} />
                {fieldErrors.confirmPassword && <span className="field-error" id="confirm-password-error">{fieldErrors.confirmPassword}</span>}
              </div>
              <button type="submit" className="login-submit" disabled={loading || !resetToken}>
                {loading ? <><LoaderCircle className="spin" size={18} /> Guardando...</> : 'Actualizar contraseña'}
              </button>
              <button type="button" className="recovery-back" onClick={() => {
                setTab('forgot-password')
                clearFeedback()
              }}>Solicitar otro enlace</button>
            </form>
          </section>
        )}

        {tab === 'login' && <nav className="login-recovery-links" aria-label="Ayuda para iniciar sesión">
          <button type="button" onClick={() => { setTab('forgot-username'); clearFeedback() }}>Olvidé mi usuario</button>
          <button type="button" onClick={() => { setTab('forgot-password'); clearFeedback() }}>Olvidé mi contraseña</button>
        </nav>}

        <footer className="login-footer"><small>Protegido por autenticación segura</small></footer>
      </section>
    </main>
  )
}
