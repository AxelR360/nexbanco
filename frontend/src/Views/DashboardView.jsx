import AdministrationPanel from './AdministrationPanel'
import { apiFetch } from '../api'
import { isValidLocalPassword } from '../utils/passwordPolicy'
import React, { useState } from 'react'
import {
  ArrowDownLeft, ArrowLeftRight, ArrowUpRight, Bell, ChevronDown, Home,
  ChevronRight, CircleHelp, HandCoins, Landmark, Menu, Search, Settings,
  ShieldCheck, LogOut, CheckCircle2, AlertCircle, X, CreditCard, Lock, Unlock, PlusCircle, WalletCards, Eye, EyeOff
} from 'lucide-react'

function ClientAccountNumber({ number }) {
  const [visible, setVisible] = useState(false)
  const masked = `••••  ••••  ••••  ${String(number || '').slice(-4)}`
  const label = visible ? 'Ocultar número de cuenta' : 'Mostrar número de cuenta'

  return (
    <button type="button" className="client-account-number" onClick={() => setVisible(!visible)}
      aria-label={visible ? `${label}: ${number}` : `${label} terminado en ${String(number || '').slice(-4)}`}>
      <span>{visible ? number : masked}</span>
      {visible ? <EyeOff size={18} aria-hidden="true" /> : <Eye size={18} aria-hidden="true" />}
    </button>
  )
}

export default function DashboardView({ controller, onPasswordChanged }) {
  const {
    user, active, menuOpen, setMenuOpen, toast, notifications, markNotificationsRead,
    navigation, notify, selectSection,
    cuentas, tarjetas, movimientos, prestamos,
    showTransferModal, setShowTransferModal,
    showLoanModal, setShowLoanModal,
    showDepositModal, setShowDepositModal,
    showWithdrawModal, setShowWithdrawModal,
    showCreateAccountModal, setShowCreateAccountModal,
    executeTransfer, executeDeposit, executeWithdrawal, executeCreateAccount,
    solicitarCredito, toggleCardStatus, requestLoan, onLogout
  } = controller

  // Transfer form state
  const [transferOrigen, setTransferOrigen] = useState('')
  const [transferDestino, setTransferDestino] = useState('')
  const [transferMonto, setTransferMonto] = useState('')
  const [transferDesc, setTransferDesc] = useState('')

  // Deposit form state
  const [depositCuenta, setDepositCuenta] = useState('')
  const [depositMonto, setDepositMonto] = useState('')
  const [depositDesc, setDepositDesc] = useState('')

  // Withdrawal form state
  const [withdrawCuenta, setWithdrawCuenta] = useState('')
  const [withdrawMonto, setWithdrawMonto] = useState('')
  const [withdrawDesc, setWithdrawDesc] = useState('')

  // Create account form state
  const [newAccTipo, setNewAccTipo] = useState('AHORROS')

  // Loan form state
  const [loanMonto, setLoanMonto] = useState('')
  const [loanPlazo, setLoanPlazo] = useState('12')
  const [showPasswordChange, setShowPasswordChange] = useState(false)
  const [currentPassword, setCurrentPassword] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [passwordChangeError, setPasswordChangeError] = useState('')
  const [passwordChangeSuccess, setPasswordChangeSuccess] = useState('')
  const [passwordChangeLoading, setPasswordChangeLoading] = useState(false)
  const [searchTerm, setSearchTerm] = useState('')
  const [searchOpen, setSearchOpen] = useState(false)
  const [notificationsOpen, setNotificationsOpen] = useState(false)

  // Calculate total balance from cuentas
  const totalBalance = cuentas.length > 0
    ? cuentas.reduce((acc, c) => acc + parseFloat(c.saldo || 0), 0).toFixed(2)
    : '0.00'

  const primaryAccount = cuentas[0] || {
    numero_cuenta: 'Sin cuentas',
    tipo: 'AHORROS',
    saldo: totalBalance,
    moneda: 'USD'
  }

  const userInitials = user.nombre
    ? user.nombre.split(' ').map(n => n[0]).join('').substring(0, 2).toUpperCase()
    : 'US'

  const handleTransferSubmit = async (e) => {
    e.preventDefault()
    const success = await executeTransfer({
      origenId: transferOrigen || (cuentas[0] ? cuentas[0].id_cuenta : 1),
      destinoId: transferDestino,
      monto: transferMonto,
      descripcion: transferDesc || 'Transferencia inmediata'
    })
    if (!success) return
    setTransferMonto('')
    setTransferDestino('')
    setTransferDesc('')
  }

  const handleDepositSubmit = (e) => {
    e.preventDefault()
    executeDeposit({
      cuentaId: depositCuenta || (cuentas[0] ? cuentas[0].id_cuenta : 1),
      monto: depositMonto,
      descripcion: depositDesc || 'Depósito de fondos'
    })
    setDepositMonto('')
    setDepositDesc('')
  }

  const handleWithdrawalSubmit = async (e) => {
    e.preventDefault()
    const success = await executeWithdrawal({
      cuentaId: withdrawCuenta || (cuentas[0] ? cuentas[0].id_cuenta : 0),
      monto: withdrawMonto,
      descripcion: withdrawDesc || 'Retiro personal',
    })
    if (success) {
      setWithdrawMonto('')
      setWithdrawDesc('')
      setWithdrawCuenta('')
    }
  }

  const handleCreateAccountSubmit = (e) => {
    e.preventDefault()
    executeCreateAccount({
      tipo: newAccTipo
    })
  }

  const handleLoanSubmit = (e) => {
    e.preventDefault()
    requestLoan({ monto: loanMonto, plazo: loanPlazo })
    setLoanMonto('')
  }

  const handlePasswordChange = async (event) => {
    event.preventDefault()
    setPasswordChangeError('')
    if (!isValidLocalPassword(newPassword)) {
      setPasswordChangeError('Usa al menos 12 caracteres y máximo 72 bytes.')
      return
    }
    if (newPassword !== confirmPassword) {
      setPasswordChangeError('Las contraseñas nuevas no coinciden.')
      return
    }

    setPasswordChangeLoading(true)
    try {
      const response = await apiFetch('/api/v1/auth/password/change', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ current_password: currentPassword, new_password: newPassword }),
      })
      const result = await response.json().catch(() => null)
      if (!response.ok || !result?.success) {
        throw new Error(result?.message || 'No se pudo actualizar la contraseña.')
      }
      setPasswordChangeSuccess(result.message)
      setCurrentPassword('')
      setNewPassword('')
      setConfirmPassword('')
    } catch (error) {
      setPasswordChangeError(error.message || 'No se pudo conectar con el servidor.')
    } finally {
      setPasswordChangeLoading(false)
    }
  }

  const closePasswordChange = () => {
    setShowPasswordChange(false)
    setCurrentPassword('')
    setNewPassword('')
    setConfirmPassword('')
    setPasswordChangeError('')
    setPasswordChangeSuccess('')
  }

  const unreadNotifications = notifications.filter(notification => !notification.read).length
  const normalizedSearch = searchTerm.trim().toLocaleLowerCase()
  const searchResults = normalizedSearch ? [
    ...cuentas
      .filter(account => [account.numero_cuenta, account.tipo, account.estado, account.moneda]
        .some(value => String(value || '').toLocaleLowerCase().includes(normalizedSearch)))
      .map(account => ({
        id: `account-${account.id_cuenta}`,
        type: 'Cuenta',
        title: `${account.tipo} ···· ${String(account.numero_cuenta || '').slice(-4)}`,
        detail: `${account.moneda} ${Number(account.saldo || 0).toFixed(2)} · ${account.estado}`,
        onClick: () => selectSection(user.rol === 'CLIENTE' ? 'Mis cuentas' : 'Cuentas & Depósitos'),
      })),
    ...movimientos
      .filter(movement => [movement.descripcion, movement.tipo, movement.referencia, movement.monto]
        .some(value => String(value || '').toLocaleLowerCase().includes(normalizedSearch)))
      .map(movement => ({
        id: `movement-${movement.id_movimiento || movement.referencia}`,
        type: 'Movimiento',
        title: movement.descripcion || movement.tipo,
        detail: `$${Number(movement.monto || 0).toFixed(2)} · ${String(movement.fecha || '').slice(0, 16)}`,
        onClick: () => selectSection('Inicio'),
      })),
    ...prestamos
      .filter(loan => [loan.estado, loan.monto, loan.plazo_meses]
        .some(value => String(value || '').toLocaleLowerCase().includes(normalizedSearch)))
      .map(loan => ({
        id: `loan-${loan.id_prestamo}`,
        type: 'Préstamo',
        title: `Solicitud #${loan.id_prestamo}`,
        detail: `$${Number(loan.monto || 0).toFixed(2)} · ${loan.estado}`,
        onClick: () => selectSection('Préstamos'),
      })),
  ].slice(0, 8) : []

  return (
    <div className={`app-shell ${user.rol === 'CLIENTE' ? 'client-app' : ''}`}>
      <aside className={`sidebar ${menuOpen ? 'open' : ''}`}>
        <div className="brand">
          <span className="brand-mark"><Landmark size={22} /></span>
          <span>Nexo<span>Bank</span></span>
        </div>
        <nav>
          <p className="nav-label">Navegación</p>
          {navigation.map(({ label, icon: Icon }) => (
            <button key={label} className={active === label ? 'active' : ''} onClick={() => selectSection(label)}>
              <Icon size={20} /> {label}
            </button>
          ))}
          <p className="nav-label secondary">Cuenta</p>
          <button onClick={onLogout} className="logout-nav-btn">
            <LogOut size={20} /> Cerrar Sesión
          </button>
          <button onClick={() => {
            setShowPasswordChange(true)
            setPasswordChangeError('')
            setPasswordChangeSuccess('')
          }} className="change-password-nav-btn">
            <Lock size={20} /> Cambiar contraseña
          </button>
        </nav>
        <div className="support">
          <CircleHelp size={19} />
          <div>
            <strong>Soporte Bancario</strong>
            <span>UTLVTE Grupo #4</span>
          </div>
        </div>
      </aside>

      {menuOpen && <button className="backdrop" aria-label="Cerrar menú" onClick={() => setMenuOpen(false)} />}

      <main>
        <header>
          <button className="menu-button" aria-label="Abrir menú" onClick={() => setMenuOpen(true)}>
            <Menu />
          </button>
          <div className="search">
            <Search size={18} />
            <input
              aria-label="Buscar"
              placeholder="Buscar movimientos, cuentas..."
              value={searchTerm}
              onFocus={() => setSearchOpen(true)}
              onChange={event => {
                setSearchTerm(event.target.value)
                setSearchOpen(true)
              }}
            />
            {searchOpen && normalizedSearch && (
              <div className="search-results" role="listbox">
                {searchResults.length ? searchResults.map(result => (
                  <button
                    key={result.id}
                    type="button"
                    role="option"
                    onClick={() => {
                      result.onClick()
                      setSearchOpen(false)
                      setSearchTerm('')
                    }}
                  >
                    <span>{result.type}</span>
                    <div><strong>{result.title}</strong><small>{result.detail}</small></div>
                  </button>
                )) : <p className="search-empty">No se encontraron resultados.</p>}
              </div>
            )}
          </div>
          <div className="header-actions">
            <div className="notification-wrapper">
              <button
                className="icon-button"
                aria-label="Notificaciones"
                aria-expanded={notificationsOpen}
                onClick={() => {
                  setNotificationsOpen(previous => !previous)
                  if (!notificationsOpen) markNotificationsRead()
                  setSearchOpen(false)
                }}
              >
                <Bell size={20} />
                {unreadNotifications > 0 && <span className="notification-badge">{unreadNotifications > 9 ? '9+' : unreadNotifications}</span>}
              </button>
              {notificationsOpen && (
                <div className="notification-panel">
                  <div className="notification-heading">
                    <div><strong>Notificaciones</strong><small>{notifications.length ? `${notifications.length} recientes` : 'Sin novedades'}</small></div>
                    <button type="button" onClick={() => setNotificationsOpen(false)} aria-label="Cerrar notificaciones"><X size={16} /></button>
                  </div>
                  <div className="notification-list">
                    {notifications.length ? notifications.map(notification => (
                      <button
                        key={notification.id}
                        type="button"
                        onClick={() => setNotificationsOpen(false)}
                        className={notification.read ? '' : 'unread'}
                      >
                        <span className="notification-dot"><CheckCircle2 size={16} /></span>
                        <div>
                          <strong>{notification.message}</strong>
                          <small>{notification.detail}</small>
                          <time>{new Date(notification.createdAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</time>
                        </div>
                      </button>
                    )) : <p className="notification-empty">No tienes notificaciones nuevas.</p>}
                  </div>
                </div>
              )}
            </div>
            <div className="profile-pill">
              <span className="avatar">{userInitials}</span>
              <div>
                <strong>{user.nombre}</strong>
                <small className={`badge-role ${user.rol.toLowerCase()}`}>{user.rol}</small>
              </div>
              <button onClick={onLogout} className="btn-logout-small" title="Cerrar sesión">
                <LogOut size={16} />
              </button>
            </div>
          </div>
        </header>

        <section className={`content ${user.rol === 'CLIENTE' ? 'client-content' : ''}`}>
          {['Gestión Clientes', 'Evaluar Préstamos', 'Reportes', 'Administrar Cuentas', 'Gestión Usuarios'].includes(active)
            ? <AdministrationPanel user={user} section={active} />
            : <>
              <div className="welcome">
                <div>
                {user.rol === 'CLIENTE'
                  ? <p>{active === 'Inicio' ? 'Tu banca, más simple y segura' : 'NexoBank · Banca personal'}</p>
                  : <p>Sesión activa como {user.username}</p>}
                <h1>{user.rol === 'CLIENTE' && active === 'Inicio'
                  ? `Hola, ${user.nombre?.split(' ')[0] || user.username}`
                  : active === 'Inicio' ? `Panel de Control · ${user.rol}` : active}</h1>
                </div>
                <div className="page-actions">
                  {active === 'Inicio' && user.rol === 'CLIENTE' && <button className="primary" onClick={() => selectSection('Mis cuentas')}>Mis cuentas</button>}
                  {['Inicio', 'Mis cuentas'].includes(active) && user.rol === 'CLIENTE' && (
                    <button className="primary" onClick={() => setShowCreateAccountModal(true)}>＋ Abrir otra cuenta</button>
                  )}
                  {active === 'Cuentas & Depósitos' && <button className="primary deposit-action" onClick={() => setShowDepositModal(true)}>＋ Registrar depósito</button>}
                  {active === 'Transferencias' && user.rol === 'CLIENTE' && <button className="primary" onClick={() => setShowTransferModal(true)}>＋ Nueva transferencia</button>}
                  {active === 'Retiros' && user.rol === 'CLIENTE' && <button className="primary" onClick={() => setShowWithdrawModal(true)}>＋ Nuevo retiro</button>}
                  {active === 'Préstamos' && user.rol === 'CLIENTE' && <button className="primary" onClick={() => setShowLoanModal(true)}>＋ Solicitar préstamo</button>}
                </div>
              </div>

              {active === 'Inicio' && <>
                <div className={`balance-grid ${user.rol === 'CLIENTE' ? 'client-balance-grid' : ''}`}>
                  <article className={`balance-card dark-card ${user.rol === 'CLIENTE' ? 'client-total-card' : ''}`}>
                    <div className="card-top"><span>Saldo total disponible</span><span className="badge-currency">{primaryAccount.moneda || 'USD'}</span></div>
                    <strong>{primaryAccount.moneda || 'USD'} {totalBalance}</strong>
                    <p>{cuentas.length ? `${cuentas.length} cuenta${cuentas.length === 1 ? '' : 's'} vinculada${cuentas.length === 1 ? '' : 's'}` : 'Aún no tienes cuentas'}</p>
                    {user.rol !== 'CLIENTE' && <div className="mini-chart" aria-hidden="true">{Array.from({ length: 10 }, (_, i) => <i key={i} />)}</div>}
                    {user.rol === 'CLIENTE' && <span className="client-card-watermark" aria-hidden="true"><Landmark size={112} /></span>}
                  </article>
                  <article className={`balance-card light-card ${user.rol === 'CLIENTE' ? 'client-stat-card' : ''}`}>
                    <div className="card-top"><span>Cuentas</span><span className="trend">{cuentas.length} activa{cuentas.length === 1 ? '' : 's'}</span></div>
                    <strong>{cuentas.length}</strong>
                    <p>{cuentas[0] ? `${cuentas[0].tipo} ···· ${String(cuentas[0].numero_cuenta || '').slice(-4)}` : 'Abre una cuenta para comenzar'}</p>
                    {user.rol !== 'CLIENTE' && <div className="bar-chart" aria-hidden="true">{Array.from({ length: 7 }, (_, i) => <i key={i} />)}</div>}
                  </article>
                  <article className={`balance-card light-card ${user.rol === 'CLIENTE' ? 'client-stat-card' : ''}`}>
                    <div className="card-top"><span>Préstamos</span><span className="trend">{prestamos.length} solicitud{prestamos.length === 1 ? '' : 'es'}</span></div>
                    <strong>{prestamos.length}</strong>
                    <p>{prestamos.length ? `Monto solicitado: USD ${prestamos.reduce((sum, p) => sum + Number(p.monto || 0), 0).toFixed(2)}` : 'Consulta las opciones disponibles'}</p>
                    {user.rol !== 'CLIENTE' && <div className="bar-chart expenses" aria-hidden="true">{Array.from({ length: 7 }, (_, i) => <i key={i} />)}</div>}
                  </article>
                </div>
                <section className="panel dashboard-shortcuts">
                  <div className="client-section-heading">
                    <div><h2>{user.rol === 'CLIENTE' ? '¿Qué necesitas hacer?' : 'Acciones rápidas'}</h2>
                      {user.rol === 'CLIENTE' && <p>Accede a tus operaciones frecuentes.</p>}</div>
                  </div>
                  <div className={`quick-grid ${user.rol === 'CLIENTE' ? 'client-quick-grid' : ''}`}>
                    {user.rol === 'CLIENTE' ? <>
                      <button onClick={() => setShowTransferModal(true)}>
                        <span className="quick-icon purple"><ArrowUpRight /></span>
                        <div><strong>Transferir</strong><small>Enviar dinero</small></div><ChevronRight />
                      </button>
                      <button onClick={() => setShowWithdrawModal(true)}>
                        <span className="quick-icon green"><ArrowDownLeft /></span>
                        <div><strong>Retirar</strong><small>Retiro de fondos</small></div><ChevronRight />
                      </button>
                      <button onClick={() => selectSection('Préstamos')}>
                        <span className="quick-icon orange"><HandCoins /></span>
                        <div><strong>Préstamos</strong><small>Ver tus solicitudes</small></div><ChevronRight />
                      </button>
                      <button onClick={() => setShowCreateAccountModal(true)}>
                        <span className="quick-icon blue"><WalletCards /></span>
                        <div><strong>Abrir cuenta</strong><small>Agregar una cuenta</small></div><ChevronRight />
                      </button>
                    </> : <>
                    <button onClick={() => selectSection(user.rol === 'SUPERADMIN' ? 'Administrar Cuentas' : 'Cuentas & Depósitos')}>
                      <span className="quick-icon purple"><ArrowUpRight /></span>
                      <div><strong>{user.rol === 'SUPERADMIN' ? 'Cuentas' : 'Depósitos'}</strong><small>{user.rol === 'SUPERADMIN' ? 'Administrar cuentas del banco' : 'Registrar abono a una cuenta'}</small></div>
                      <ChevronRight />
                    </button>
                    <button onClick={() => selectSection('Evaluar Préstamos')}>
                      <span className="quick-icon orange"><HandCoins /></span>
                      <div><strong>Evaluar préstamos</strong><small>Revisar solicitudes</small></div>
                      <ChevronRight />
                    </button>
                    </>}
                  </div>
                </section>
                <MovementList movimientos={movimientos} title={user.rol === 'CLIENTE' ? 'Actividad reciente' : 'Movimientos recientes'} />
              </>}

              {(active === 'Mis cuentas' || active === 'Cuentas & Depósitos') && <>
                {user.rol === 'CLIENTE' && <div className="client-section-heading account-section-heading">
                  <div><h2>Tus cuentas</h2><p>Consulta saldos y estado de tus productos.</p></div>
                  <button className="primary" onClick={() => setShowCreateAccountModal(true)}>＋ Abrir cuenta</button>
                </div>}
                <div className={`account-grid ${user.rol === 'CLIENTE' ? 'client-account-grid' : ''}`}>
                  {cuentas.length ? cuentas.map(account => (
                    <article className={`panel account-card ${user.rol === 'CLIENTE' ? 'client-account-card' : ''}`} key={account.id_cuenta}>
                      {user.rol === 'CLIENTE' ? <>
                        <div className="client-account-top"><span className="client-account-icon"><Landmark size={18} /></span>
                          <span className={`badge-card-status ${String(account.estado).toLowerCase()}`}>{account.estado}</span></div>
                        <span className="client-account-type">{account.tipo === 'AHORROS' ? 'Cuenta de ahorros' : account.tipo}</span>
                        <ClientAccountNumber number={account.numero_cuenta} />
                        <span className="client-account-balance-label">Saldo disponible</span>
                        <b>{account.moneda} {Number(account.saldo).toFixed(2)}</b>
                      </> : <>
                        <div className="card-top"><span>{account.tipo}</span><span className={`badge-card-status ${String(account.estado).toLowerCase()}`}>{account.estado}</span></div>
                        <strong>{account.numero_cuenta}</strong>
                        {user.rol !== 'CLIENTE' && <p>{account.nombres} {account.apellidos}</p>}
                        <p>Saldo disponible</p>
                        <b>{account.moneda} {Number(account.saldo).toFixed(2)}</b>
                      </>}
                    </article>
                  )) : <div className="panel empty-state"><h2>Aún no tienes cuentas</h2><p>Abre una cuenta para empezar a usar los servicios bancarios.</p></div>}
                </div>
                {user.rol === 'CLIENTE'
                  ? <MovementList movimientos={movimientos} />
                  : <p className="panel">Selecciona “Registrar depósito” para abonar fondos a una cuenta.</p>}
              </>}

              {active === 'Transferencias' && <>
                <section className="panel page-intro">
                  <h2>Transfiere entre cuentas</h2>
                  <p>Elige tu cuenta de origen, ingresa la cuenta de destino y confirma el monto. La operación se valida y procesa de forma segura.</p>
                  {user.rol === 'CLIENTE' && <button className="primary" onClick={() => setShowTransferModal(true)}>Iniciar transferencia</button>}
                </section>
                <MovementList movimientos={movimientos} title="Actividad reciente" />
              </>}

              {active === 'Retiros' && user.rol === 'CLIENTE' && <>
                <section className="panel page-intro">
                  <h2>Retira fondos de tus cuentas</h2>
                  <p>Solo puedes retirar de una cuenta propia activa y con saldo suficiente.</p>
                  <button className="primary" onClick={() => setShowWithdrawModal(true)}>Iniciar retiro</button>
                </section>
                <MovementList movimientos={movimientos} title="Movimientos recientes" />
              </>}

              {active === 'Tarjetas' && <CardList tarjetas={tarjetas} user={user} onToggle={toggleCardStatus} onRequestCredit={solicitarCredito} />}

              {active === 'Préstamos' && <>
                <section className="panel page-intro">
                  <h2>Mis solicitudes de préstamo</h2>
                  <p>Consulta el monto, plazo y estado de cada solicitud.</p>
                </section>
                {prestamos.length ? <div className="loan-grid">{prestamos.map(loan => (
                  <article className="panel loan-card" key={loan.id_prestamo}>
                    <div className="card-top"><span>Solicitud #{loan.id_prestamo}</span><span className={`badge-card-status ${String(loan.estado).toLowerCase()}`}>{loan.estado}</span></div>
                    <strong>$ {Number(loan.monto).toFixed(2)}</strong>
                    <p>Plazo: {loan.plazo_meses} meses · Tasa anual: {loan.tasa_anual}%</p>
                    <small>Solicitado: {String(loan.solicitado_en || '').slice(0, 10)}</small>
                  </article>
                ))}</div> : <div className="panel empty-state"><p>No tienes solicitudes de préstamo.</p></div>}
              </>}
            </>}
        </section>
      </main>

      {user.rol === 'CLIENTE' && <nav className="client-mobile-nav" aria-label="Navegación principal">
        {[
          ['Inicio', Home],
          ['Mis cuentas', WalletCards],
          ['Transferencias', ArrowLeftRight],
          ['Retiros', HandCoins],
          ['Tarjetas', CreditCard],
        ].map(([label, Icon]) => (
          <button key={label} type="button" className={active === label ? 'active' : ''}
            aria-current={active === label ? 'page' : undefined} onClick={() => selectSection(label)}>
            <Icon size={19} /><span>{label === 'Mis cuentas' ? 'Cuentas' : label}</span>
          </button>
        ))}
        <button type="button" className="client-mobile-more" onClick={() => setMenuOpen(true)}>
          <Menu size={19} /><span>Más</span>
        </button>
      </nav>}

      {/* MODAL TRANSFERENCIA (CU-02, RF-11) */}
      {showTransferModal && user.rol === 'CLIENTE' && (
        <div className="modal-backdrop">
          <div className="modal-content">
            <div className="modal-header">
              <h3><ArrowLeftRight size={20} /> Transferencia Bancaria Simulada</h3>
              <button className="btn-close" onClick={() => setShowTransferModal(false)}><X size={18} /></button>
            </div>
            <form onSubmit={handleTransferSubmit}>
              <div className="form-group">
                <label>Cuenta de Origen</label>
                <select value={transferOrigen} onChange={(e) => setTransferOrigen(e.target.value)} required>
                  <option value="">{cuentas.length ? 'Selecciona una cuenta' : 'Sin cuentas disponibles'}</option>
                  {cuentas.map(c => (
                    <option key={c.id_cuenta} value={c.id_cuenta}>
                      {c.numero_cuenta}{c.nombres ? ` · ${c.nombres} ${c.apellidos}` : ''} ({c.tipo}) - Saldo: ${c.saldo}
                    </option>
                  ))}
                </select>
              </div>

              <div className="form-group">
                <label>Cuenta de Destino (ID o Número)</label>
                <input
                  type="text"
                  placeholder="Ej. 2 o 2200000002 (Melany Zambrano)"
                  value={transferDestino}
                  onChange={(e) => setTransferDestino(e.target.value)}
                  required
                />
              </div>

              <div className="form-group">
                <label>Monto a Transferir ($ USD)</label>
                <input
                  type="number"
                  step="0.01"
                  min="0.01"
                  placeholder="0.00"
                  value={transferMonto}
                  onChange={(e) => setTransferMonto(e.target.value)}
                  required
                />
              </div>

              <div className="form-group">
                <label>Descripción / Concepto</label>
                <input
                  type="text"
                  placeholder="Ej. Pago de servicios, transferencia personal"
                  value={transferDesc}
                  onChange={(e) => setTransferDesc(e.target.value)}
                />
              </div>

              <div className="modal-actions">
                <button type="button" className="btn-cancel" onClick={() => setShowTransferModal(false)}>Cancelar</button>
                <button type="submit" className="primary" disabled={!cuentas.length}>Confirmar Transferencia</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* MODAL DEPÓSITO */}
      {showDepositModal && user.rol !== 'CLIENTE' && (
        <div className="modal-backdrop">
          <div className="modal-content">
            <div className="modal-header">
              <h3><ArrowDownLeft size={20} /> Realizar Depósito de Fondos</h3>
              <button className="btn-close" onClick={() => setShowDepositModal(false)}><X size={18} /></button>
            </div>
            <form onSubmit={handleDepositSubmit}>
              <div className="form-group">
                <label>Cuenta de Destino</label>
                <select value={depositCuenta} onChange={(e) => setDepositCuenta(e.target.value)} required>
                  <option value="">{cuentas.length ? 'Selecciona una cuenta' : 'Sin cuentas disponibles'}</option>
                  {cuentas.map(c => (
                    <option key={c.id_cuenta} value={c.id_cuenta}>
                      {c.numero_cuenta} ({c.tipo}) - Saldo actual: ${c.saldo}
                    </option>
                  ))}
                </select>
              </div>

              <div className="form-group">
                <label>Monto a Depositar ($ USD)</label>
                <input
                  type="number"
                  step="0.01"
                  min="0.01"
                  placeholder="Ej. 100.00"
                  value={depositMonto}
                  onChange={(e) => setDepositMonto(e.target.value)}
                  required
                />
              </div>

              <div className="form-group">
                <label>Concepto / Detalle</label>
                <input
                  type="text"
                  placeholder="Ej. Depósito en efectivo, abono de nómina"
                  value={depositDesc}
                  onChange={(e) => setDepositDesc(e.target.value)}
                />
              </div>

              <div className="modal-actions">
                <button type="button" className="btn-cancel" onClick={() => setShowDepositModal(false)}>Cancelar</button>
                <button type="submit" className="primary" style={{ background: '#10b981', borderColor: '#10b981' }} disabled={!cuentas.length}>Confirmar Depósito</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {showWithdrawModal && user.rol === 'CLIENTE' && (
        <div className="modal-backdrop">
          <div className="modal-content">
            <div className="modal-header">
              <h3><ArrowUpRight size={20} /> Retiro de fondos</h3>
              <button className="btn-close" onClick={() => setShowWithdrawModal(false)}><X size={18} /></button>
            </div>
            <form onSubmit={handleWithdrawalSubmit}>
              <div className="form-group">
                <label>Cuenta propia</label>
                <select value={withdrawCuenta} onChange={event => setWithdrawCuenta(event.target.value)} required>
                  <option value="">Selecciona una cuenta activa</option>
                  {cuentas.filter(account => account.estado === 'ACTIVA').map(account => (
                    <option key={account.id_cuenta} value={account.id_cuenta}>
                      {account.numero_cuenta} · saldo {account.moneda} {Number(account.saldo).toFixed(2)}
                    </option>
                  ))}
                </select>
              </div>
              <div className="form-group">
                <label>Monto a retirar</label>
                <input type="number" step="0.01" min="0.01" value={withdrawMonto}
                  onChange={event => setWithdrawMonto(event.target.value)} required />
              </div>
              <div className="form-group">
                <label>Descripción (opcional)</label>
                <input type="text" maxLength="150" value={withdrawDesc}
                  onChange={event => setWithdrawDesc(event.target.value)} />
              </div>
              <div className="modal-actions">
                <button type="button" className="btn-cancel" onClick={() => setShowWithdrawModal(false)}>Cancelar</button>
                <button type="submit" className="primary" disabled={!cuentas.some(account => account.estado === 'ACTIVA')}>Confirmar retiro</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* MODAL APERTURA NUEVA CUENTA */}
      {showCreateAccountModal && user.rol === 'CLIENTE' && (
        <div className="modal-backdrop">
          <div className="modal-content">
            <div className="modal-header">
              <h3><Landmark size={20} /> Apertura de Nueva Cuenta Bancaria</h3>
              <button className="btn-close" onClick={() => setShowCreateAccountModal(false)}><X size={18} /></button>
            </div>
            <form onSubmit={handleCreateAccountSubmit}>
              <div className="form-group">
                <label>Tipo de Cuenta</label>
                <select value={newAccTipo} onChange={(e) => setNewAccTipo(e.target.value)}>
                  <option value="AHORROS">Cuenta de Ahorros</option>
                  <option value="CORRIENTE">Cuenta Corriente</option>
                </select>
              </div>

              <p>Tu cuenta se abrirá con un saldo de $0,00.</p>

              <div className="modal-actions">
                <button type="button" className="btn-cancel" onClick={() => setShowCreateAccountModal(false)}>Cancelar</button>
                <button type="submit" className="primary">Abrir Cuenta</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* MODAL SOLICITUD PRÉSTAMO (CU-03, RF-14) */}
      {showLoanModal && user.rol === 'CLIENTE' && (
        <div className="modal-backdrop">
          <div className="modal-content">
            <div className="modal-header">
              <h3><HandCoins size={20} /> Solicitud de Préstamo Simulado</h3>
              <button className="btn-close" onClick={() => setShowLoanModal(false)}><X size={18} /></button>
            </div>
            <form onSubmit={handleLoanSubmit}>
              <div className="form-group">
                <label>Monto Solicitado ($ USD)</label>
                <input
                  type="number"
                  step="50"
                  min="100"
                  placeholder="Ej. 1500.00"
                  value={loanMonto}
                  onChange={(e) => setLoanMonto(e.target.value)}
                  required
                />
              </div>

              <div className="form-group">
                <label>Plazo en Meses</label>
                <select value={loanPlazo} onChange={(e) => setLoanPlazo(e.target.value)}>
                  <option value="6">6 meses</option>
                  <option value="12">12 meses (1 año)</option>
                  <option value="24">24 meses (2 años)</option>
                  <option value="36">36 meses (3 años)</option>
                </select>
              </div>

              <div className="loan-preview">
                <small>Tasa referencial anual: <strong>14.5%</strong> (Simulación académica)</small>
              </div>

              <div className="modal-actions">
                <button type="button" className="btn-cancel" onClick={() => setShowLoanModal(false)}>Cancelar</button>
                <button type="submit" className="primary">Enviar Solicitud</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {showPasswordChange && (
        <div className="modal-backdrop">
          <section className="modal-content" role="dialog" aria-modal="true" aria-labelledby="password-change-title">
            <div className="modal-header">
              <h3 id="password-change-title"><Lock size={20} /> Cambiar contraseña</h3>
              <button className="btn-close" aria-label="Cerrar" onClick={closePasswordChange}>
                <X size={18} />
              </button>
            </div>
            {passwordChangeSuccess ? (
              <>
                <p className="login-alert success" role="status">{passwordChangeSuccess}</p>
                <div className="modal-actions">
                  <button type="button" className="primary" onClick={() => {
                    closePasswordChange()
                    onPasswordChanged?.()
                  }}>Volver al inicio de sesión</button>
                </div>
              </>
            ) : (
              <form onSubmit={handlePasswordChange}>
                {passwordChangeError && <p className="login-alert error" role="alert">{passwordChangeError}</p>}
                <div className="form-group">
                  <label htmlFor="current-account-password">Contraseña actual</label>
                  <input id="current-account-password" type="password" autoComplete="current-password"
                    value={currentPassword} onChange={(event) => setCurrentPassword(event.target.value)} required />
                </div>
                <div className="form-group">
                  <label htmlFor="new-account-password">Nueva contraseña</label>
                  <input id="new-account-password" type="password" autoComplete="new-password"
                    value={newPassword} onChange={(event) => setNewPassword(event.target.value)} required />
                  <small className="field-help">Al menos 12 caracteres y máximo 72 bytes.</small>
                </div>
                <div className="form-group">
                  <label htmlFor="confirm-account-password">Confirma la nueva contraseña</label>
                  <input id="confirm-account-password" type="password" autoComplete="new-password"
                    value={confirmPassword} onChange={(event) => setConfirmPassword(event.target.value)} required />
                </div>
                <div className="modal-actions">
                  <button type="button" className="btn-cancel" onClick={closePasswordChange}>Cancelar</button>
                  <button type="submit" className="primary" disabled={passwordChangeLoading}>
                    {passwordChangeLoading ? 'Actualizando...' : 'Guardar contraseña'}
                  </button>
                </div>
              </form>
            )}
          </section>
        </div>
      )}

      {toast && <div className="toast">{toast}</div>}
    </div>
  )
}

function MovementList({ movimientos, title = 'Movimientos recientes' }) {
  return <article className="panel movements">
    <div className="panel-heading">
      <div>
        <h2>{title}</h2>
        <p>Historial de movimientos de la cuenta principal</p>
      </div>
    </div>
    <div className="movement-list">
      {movimientos.length ? movimientos.map(item => (
        <div className="movement" key={item.id_movimiento || item.referencia}>
          <span className={`movement-icon ${item.tipo === 'DEPOSITO' ? 'in' : 'out'}`}>
            {item.tipo === 'DEPOSITO' ? <ArrowDownLeft /> : <ArrowUpRight />}
          </span>
          <div>
            <strong>{item.descripcion || item.tipo}</strong>
            <small>Ref: {(item.referencia || '').substring(0, 18)}...</small>
          </div>
          <time>{(item.fecha || '').substring(0, 16)}</time>
          <b className={item.tipo === 'DEPOSITO' ? 'positive' : ''}>
            {item.tipo === 'DEPOSITO' ? '+' : '-'} $ {Number(item.monto || 0).toFixed(2)}
          </b>
        </div>
      )) : <div className="movement-empty"><p>No hay movimientos registrados para esta cuenta.</p></div>}
    </div>
  </article>
}

function CardList({ tarjetas, user, onToggle, onRequestCredit }) {
  return <article className="panel card-panel">
    {[['CREDITO', 'Tarjetas de crédito'], ['DEBITO', 'Tarjetas de débito']].map(([tipo, titulo]) => {
      const group = tarjetas.filter(card => card.tipo === tipo)
      return <section key={tipo}>
        <h2>{titulo}</h2>
        {tipo === 'CREDITO' && user.rol === 'CLIENTE' && <>
          <p>Evaluación simulada con el historial de tus cuentas.</p>
          <button type="button" className="outline-button" onClick={onRequestCredit}>Solicitar tarjeta de crédito</button>
        </>}
        {group.length ? group.map(card => (
          <div key={card.id_tarjeta} className={`bank-card ${card.estado === 'BLOQUEADA' ? 'blocked' : ''}`}>
            <div className="card-header-inner">
              <span>NEXO BANK · {card.tipo}</span>
              <span className={`badge-card-status ${String(card.estado).toLowerCase()}`}>{card.estado}</span>
            </div>
            <div className="chip" />
            <strong>•••• &nbsp; •••• &nbsp; •••• &nbsp; {card.ultimos4}</strong>
            <footer>
              <span><small>TITULAR</small>{card.titular}</span>
              <span><small>VENCE</small>{card.vencimiento ? card.vencimiento.substring(0, 7) : '12/29'}</span>
            </footer>
            <button className="btn-card-toggle" onClick={() => onToggle(card.id_tarjeta, card.estado)}>
              {card.estado === 'ACTIVA' ? <Lock size={14} /> : <Unlock size={14} />}
              {card.estado === 'ACTIVA' ? 'Bloquear Tarjeta' : 'Desbloquear Tarjeta'}
            </button>
          </div>
        )) : <p>No hay tarjetas asignadas de este tipo.</p>}
      </section>
    })}
  </article>
}
