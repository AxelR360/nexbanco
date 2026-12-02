import React, { useEffect, useRef, useState } from 'react'
import { apiFetch } from '../api'
import {
  CircleCheck, CircleX, History, KeyRound, Link2, Mail, MapPin,
  Pencil, Phone, Plus, Save, Search, ShieldCheck, UserRound, Users,
  WalletCards,
} from 'lucide-react'

export default function AdministrationPanel({ user, section = 'Gestión Clientes' }) {
  const [clients, setClients] = useState([])
  const [loans, setLoans] = useState([])
  const [reports, setReports] = useState(null)
  const [users, setUsers] = useState([])
  const [accounts, setAccounts] = useState([])
  const [managedAccountId, setManagedAccountId] = useState(null)
  const [withdrawalForms, setWithdrawalForms] = useState({})
  const [withdrawalPending, setWithdrawalPending] = useState(null)
  const [roleEdits, setRoleEdits] = useState({})
  const [accountReasons, setAccountReasons] = useState({})
  const [accountAudits, setAccountAudits] = useState({})
  const [message, setMessage] = useState('')
  const [searchTerm, setSearchTerm] = useState('')
  const [editingClient, setEditingClient] = useState(null)
  const [savingClient, setSavingClient] = useState(false)
  const [clientEditError, setClientEditError] = useState('')
  const clientDialog = useRef(null)
  const [loading, setLoading] = useState(true)
  async function request(path, method = 'GET', body) {
    const response = await apiFetch('/api/v1' + path, {
      method,
      headers: { 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined,
    })
    const result = await response.json()
    if (!response.ok) throw new Error(result.message || 'No se pudo completar la operación')
    return result.data
  }
  async function reload() {
    setLoading(true)
    try {
      setClients(await request('/clientes'))
      setLoans(await request('/prestamos'))
      if (user.rol === 'ADMIN' || user.rol === 'SUPERADMIN') {
        setReports(await request('/reportes'))
      }
      if (user.rol === 'SUPERADMIN') {
        if (section === 'Gestión Usuarios') setUsers(await request('/usuarios'))
        if (section === 'Administrar Cuentas') {
          setAccounts(await request('/administracion/cuentas'))
        }
      }
    } catch (error) { setMessage(error.message) }
    finally { setLoading(false) }
  }
  useEffect(() => {
    setManagedAccountId(null)
    reload()
  }, [section, user.rol])
  useEffect(() => {
    const dialog = clientDialog.current
    if (dialog && !dialog.open) dialog.showModal()
  }, [editingClient])

  async function saveClient(event, id) {
    event.preventDefault()
    if (savingClient) return
    setSavingClient(true)
    setClientEditError('')
    try {
      await request('/clientes/' + id, 'PATCH', Object.fromEntries(new FormData(event.currentTarget)))
      setMessage('Datos del cliente actualizados')
      clientDialog.current?.close()
      await reload()
    } catch (error) {
      setClientEditError(error.message)
    } finally {
      setSavingClient(false)
    }
  }
  async function decide(id, estado) {
    try {
      await request('/prestamos/' + id + '/estado', 'PATCH', { estado })
      setMessage(estado === 'APROBADO' ? 'Préstamo aprobado y abonado' : 'Solicitud actualizada')
      await reload()
    } catch (error) { setMessage(error.message) }
  }
  async function linkUser(event) {
    event.preventDefault()
    const form = event.currentTarget
    try {
      await request('/usuarios', 'POST', Object.fromEntries(new FormData(form)))
      form.reset()
      setMessage('Usuario vinculado')
      await reload()
    } catch (error) { setMessage(error.message) }
  }
  function editUserRole(item, changes) {
    setRoleEdits(previous => ({
      ...previous,
      [item.id_usuario]: {
        rol: item.rol,
        id_cliente: item.id_cliente || '',
        ...previous[item.id_usuario],
        ...changes,
      },
    }))
  }
  async function saveUserRole(event, item) {
    event.preventDefault()
    const edit = roleEdits[item.id_usuario] || { rol: item.rol, id_cliente: item.id_cliente || '' }
    try {
      await request(`/usuarios/${item.id_usuario}/rol`, 'PATCH', {
        rol: edit.rol,
        id_cliente: edit.rol === 'CLIENTE' ? edit.id_cliente : null,
      })
      setRoleEdits(previous => {
        const next = { ...previous }
        delete next[item.id_usuario]
        return next
      })
      setMessage(`Rol actualizado para ${item.username}`)
      await reload()
    } catch (error) { setMessage(error.message) }
  }
  async function updateAccountState(account, estado) {
    try {
      const motivo = accountReasons[account.id_cuenta]?.trim() || ''
      if (!motivo) {
        setMessage('Indica el motivo antes de cambiar el estado de la cuenta.')
        return
      }
      await request(`/administracion/cuentas/${account.id_cuenta}/estado`, 'PATCH', { estado, motivo })
      setMessage(`Cuenta ${account.numero_cuenta}: ${estado.toLowerCase()}`)
      setAccountReasons(previous => ({ ...previous, [account.id_cuenta]: '' }))
      setManagedAccountId(null)
      await reload()
    } catch (error) { setMessage(error.message) }
  }
  async function deleteAccount(account) {
    const motivo = accountReasons[account.id_cuenta]?.trim()
    if (!motivo || !window.confirm(`\u00BFEliminar permanentemente la cuenta ${account.numero_cuenta}? Este cambio es irreversible.`)) return

    try {
      await request(`/administracion/cuentas/${account.id_cuenta}`, 'DELETE', { motivo })
      setMessage(`Cuenta ${account.numero_cuenta} eliminada permanentemente`)
      setManagedAccountId(null)
      await reload()
    } catch (error) { setMessage(error.message) }
  }

  async function showAccountAudit(accountId) {
    try {
      const audit = await request(`/administracion/cuentas/${accountId}/auditoria`)
      setAccountAudits(previous => ({ ...previous, [accountId]: audit }))
    } catch (error) { setMessage(error.message) }
  }
  async function withdrawFromAccount(account) {
    const form = withdrawalForms[account.id_cuenta] || {}
    const amount = String(form.amount || '').trim()
    const reason = String(form.reason || '').trim()
    if (!amount || !reason) {
      setMessage('Indica el monto y el motivo del retiro.')
      return
    }
    const storageKey = `banco_superadmin_retiro_${user.id_usuario}_${account.id_cuenta}`
    const requestData = JSON.stringify([account.id_cuenta, amount, reason])
    let operation
    try {
      let saved
      try {
        saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null')
      } catch {
        sessionStorage.removeItem(storageKey)
      }
      operation = saved?.requestData === requestData
        ? saved
        : { requestData, id: crypto.randomUUID() }
      sessionStorage.setItem(storageKey, JSON.stringify(operation))
      setWithdrawalPending(account.id_cuenta)
      const response = await apiFetch('/api/v1/movimientos/retiro', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Idempotency-Key': operation.id,
        },
        body: JSON.stringify({
          id_cuenta: account.id_cuenta,
          monto: amount,
          descripcion: 'Retiro administrativo',
          motivo: reason,
        }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'No se pudo completar el retiro')
      sessionStorage.removeItem(storageKey)
      setWithdrawalForms(previous => ({ ...previous, [account.id_cuenta]: { amount: '', reason: '' } }))
      setMessage(`Retiro realizado. Referencia: ${result.data.referencia}`)
      setManagedAccountId(null)
      await reload()
    } catch (error) {
      setMessage(error.message)
    } finally {
      setWithdrawalPending(null)
    }
  }
  const showClients = section === 'Gestión Clientes'
  const showLoans = section === 'Evaluar Préstamos'
  const showAccounts = section === 'Administrar Cuentas' && user.rol === 'SUPERADMIN'
  const showUsers = section === 'Gestión Usuarios' && user.rol === 'SUPERADMIN'
  const showReports = section === 'Reportes' && ['ADMIN', 'SUPERADMIN'].includes(user.rol)
  const search = searchTerm.trim().toLocaleLowerCase()
  const filteredClients = clients.filter(client => [
    client.identificacion, client.nombres, client.apellidos, client.correo, client.telefono,
  ].some(value => String(value || '').toLocaleLowerCase().includes(search)))
  const filteredUsers = users.filter(item => [
    item.username, item.rol, item.estado, item.id_cliente, item.keycloak_id,
  ].some(value => String(value || '').toLocaleLowerCase().includes(search)))
  const account = accounts.find(item => item.id_cuenta === managedAccountId)
  const filteredAccounts = accounts.filter(account => [
    account.numero_cuenta, account.nombres, account.apellidos, account.identificacion,
    account.tipo, account.estado,
  ].some(value => String(value || '').toLocaleLowerCase().includes(search)))
  const filteredLoans = loans.filter(loan => [
    loan.nombres, loan.apellidos, loan.estado, loan.monto,
  ].some(value => String(value || '').toLocaleLowerCase().includes(search)))
  const activeUsers = users.filter(item => item.estado === 'ACTIVO').length
  const linkedUsers = users.filter(item => Boolean(item.keycloak_id)).length
  const activeClients = clients.filter(client => client.estado === 'ACTIVO').length
  const activeAccounts = accounts.filter(account => account.estado === 'ACTIVA').length
  const totalAccountBalance = accounts.reduce((total, account) => total + Number(account.saldo || 0), 0)
  const panelDescription = showClients
    ? 'Consulta y actualiza la información de los clientes del banco.'
    : showUsers
      ? 'Administra roles y vincula identidades de Keycloak.'
      : showAccounts
        ? 'Supervisa cuentas y gestiona acciones administrativas con trazabilidad.'
        : showLoans
          ? 'Revisa y gestiona las solicitudes de crédito.'
          : 'Consulta los indicadores de operación del banco.'
  const statusBadge = status => (
    <span className={`admin-status status-${String(status || 'desconocido').toLowerCase().replace(/[^a-z0-9]+/g, '-')}`}>
      <span aria-hidden="true" />{status || 'Sin estado'}
    </span>
  )
  const searchToolbar = (count, placeholder, action = null) => (
    <div className="admin-toolbar">
      <label className="admin-search">
        <Search size={17} aria-hidden="true" />
        <input
          type="search"
          value={searchTerm}
          onChange={event => setSearchTerm(event.target.value)}
          placeholder={placeholder}
          aria-label={placeholder}
        />
      </label>
      <span className="admin-result-count">{count} {count === 1 ? 'resultado' : 'resultados'}</span>
      {action}
    </div>
  )
  return <section className="admin-panel">
    <div className="admin-heading">
      <div>
        <span className="admin-eyebrow">NEXOBANK · ADMINISTRACIÓN</span>
        <h1>{section}</h1>
        <p>{panelDescription}</p>
      </div>
      <span className="admin-secure-label"><ShieldCheck size={17} /> Gestión segura</span>
    </div>
    {message && <p className="admin-message" role="status">{message}</p>}
    {loading && <p className="admin-loading" role="status">Cargando información…</p>}
    {showUsers && <>
      <div className="admin-metrics">
        <article className="admin-metric"><span className="metric-icon users"><Users size={19} /></span><div><small>Usuarios registrados</small><strong>{users.length}</strong></div></article>
        <article className="admin-metric"><span className="metric-icon active"><CircleCheck size={19} /></span><div><small>Usuarios activos</small><strong>{activeUsers}</strong></div></article>
        <article className="admin-metric"><span className="metric-icon linked"><Link2 size={19} /></span><div><small>Vinculados a Keycloak</small><strong>{linkedUsers}</strong></div></article>
      </div>
      <div className="admin-section-heading">
        <div><h2>Usuarios del banco</h2><p>Asigna roles y revisa el estado de las identidades.</p></div>
      </div>
      {searchToolbar(filteredUsers.length, 'Buscar usuario, rol o estado…', (
        <details className="admin-link-details">
          <summary><Plus size={16} /> Vincular usuario</summary>
          <form onSubmit={linkUser} className="admin-link-form">
            <label>ID de Keycloak<input name="keycloak_id" required minLength={36} maxLength={36} placeholder="UUID de Keycloak" /></label>
            <label>Usuario<input name="username" required maxLength={60} placeholder="Nombre de usuario" /></label>
            <label>Rol<select name="rol"><option>CLIENTE</option><option>ASESOR</option><option>ADMIN</option><option>SUPERADMIN</option></select></label>
            <label>Cliente asociado<select name="id_cliente" defaultValue=""><option value="">Selecciona un cliente</option>
              {clients.map(client => <option key={client.id_cliente} value={client.id_cliente}>{client.nombres} {client.apellidos} · #{client.id_cliente}</option>)}
            </select></label>
            <button type="submit"><Link2 size={16} /> Vincular con Keycloak</button>
          </form>
        </details>
      ))}
      <div className="admin-table-wrap">
        <table className="admin-table">
          <thead><tr><th>Usuario</th><th>Estado</th><th>Vinculación</th><th>Rol y cliente</th><th>Acción</th></tr></thead>
          <tbody>{filteredUsers.map(item => {
            const edit = roleEdits[item.id_usuario] || { rol: item.rol, id_cliente: item.id_cliente || '' }
            return <tr key={item.id_usuario}>
              <td><div className="admin-identity"><span className="admin-avatar"><UserRound size={17} /></span><div><strong>{item.username}</strong><small>ID {item.id_usuario}</small></div></div></td>
              <td>{statusBadge(item.estado)}</td>
              <td>{item.keycloak_id
                ? <span className="admin-linked"><Link2 size={15} /> Vinculado</span>
                : <span className="admin-unlinked">Sin vincular</span>}</td>
              <td><form id={`role-form-${item.id_usuario}`} className="admin-role-form" onSubmit={event => saveUserRole(event, item)}>
                <select aria-label={`Rol de ${item.username}`} value={edit.rol} onChange={event => editUserRole(item, { rol: event.target.value })}>
                  <option value="CLIENTE">CLIENTE</option><option value="ASESOR">ASESOR</option><option value="ADMIN">ADMIN</option><option value="SUPERADMIN">SUPERADMIN</option>
                </select>
                {edit.rol === 'CLIENTE' && <select aria-label={`Cliente asociado a ${item.username}`} value={edit.id_cliente}
                  onChange={event => editUserRole(item, { id_cliente: event.target.value })} required>
                  <option value="">Selecciona cliente</option>
                  {clients.map(client => <option key={client.id_cliente} value={client.id_cliente}>{client.nombres} {client.apellidos} · #{client.id_cliente}</option>)}
                </select>}
              </form></td>
              <td><button className="admin-button secondary" type="submit" form={`role-form-${item.id_usuario}`}
                disabled={Number(item.id_usuario) === Number(user.id_usuario) && edit.rol !== user.rol}>
                <Save size={15} /> Guardar
              </button></td>
            </tr>
          })}</tbody>
        </table>
        {!loading && filteredUsers.length === 0 && <p className="admin-empty">No se encontraron usuarios.</p>}
      </div>
    </>}
    {showAccounts && !account && <>
      <div className="admin-metrics">
        <article className="admin-metric"><span className="metric-icon accounts"><WalletCards size={19} /></span><div><small>Cuentas registradas</small><strong>{accounts.length}</strong></div></article>
        <article className="admin-metric"><span className="metric-icon active"><CircleCheck size={19} /></span><div><small>Cuentas activas</small><strong>{activeAccounts}</strong></div></article>
        <article className="admin-metric"><span className="metric-icon balance"><span>$</span></span><div><small>Saldo total</small><strong>{accounts[0]?.moneda || 'USD'} {totalAccountBalance.toFixed(2)}</strong></div></article>
      </div>
      <div className="admin-section-heading">
        <div><h2>Cuentas de clientes</h2><p>Las acciones críticas requieren un motivo y quedan registradas.</p></div>
      </div>
      {searchToolbar(filteredAccounts.length, 'Buscar cuenta, titular o estado…')}
      <div className="admin-table-wrap">
        <table className="admin-table">
          <thead><tr><th>Cuenta y titular</th><th>Tipo</th><th>Saldo</th><th>Estado</th><th>Administración</th></tr></thead>
          <tbody>{filteredAccounts.map(account => <tr key={account.id_cuenta}>
            <td><div className="admin-identity"><span className="admin-avatar account"><WalletCards size={17} /></span><div>
              <strong>•••• {String(account.numero_cuenta).slice(-4)}</strong><small>{account.nombres} {account.apellidos}</small>
            </div></div></td>
            <td>{account.tipo}</td>
            <td className="admin-money">{account.moneda} {Number(account.saldo).toFixed(2)}</td>
            <td>{statusBadge(account.estado)}</td>
            <td><button className="admin-button secondary" type="button"
              onClick={() => {
                setMessage('')
                setManagedAccountId(account.id_cuenta)
              }}>Gestionar</button></td>
          </tr>)}</tbody>
        </table>
        {!loading && filteredAccounts.length === 0 && <p className="admin-empty">No se encontraron cuentas.</p>}
      </div>
    </>}
    {showAccounts && account && <>
      <button className="admin-button secondary" type="button" autoFocus
        disabled={withdrawalPending === account.id_cuenta}
        onClick={() => {
          setMessage('')
          setManagedAccountId(null)
        }}>Volver a cuentas</button>
      <div className="admin-section-heading">
        <div>
          <h2>Gestionar cuenta terminada en {String(account.numero_cuenta).slice(-4)}</h2>
          <p>{account.nombres} {account.apellidos} · {account.tipo}</p>
        </div>
        <strong>{account.moneda} {Number(account.saldo).toFixed(2)}</strong>
        {statusBadge(account.estado)}
      </div>
      <div className="admin-account-actions">
        {account.estado === 'ACTIVA' && <div className="admin-action-block">
          <h4>Retiro administrativo</h4>
          <div className="admin-form-grid">
            <label>Monto<input type="number" min="0.01" step="0.01" value={withdrawalForms[account.id_cuenta]?.amount || ''}
              onChange={event => setWithdrawalForms(previous => ({
                ...previous, [account.id_cuenta]: { ...previous[account.id_cuenta], amount: event.target.value },
              }))} /></label>
            <label>Motivo del retiro<input maxLength={250} value={withdrawalForms[account.id_cuenta]?.reason || ''}
              onChange={event => setWithdrawalForms(previous => ({
                ...previous, [account.id_cuenta]: { ...previous[account.id_cuenta], reason: event.target.value },
              }))} /></label>
          </div>
          <button className="admin-button primary" type="button" disabled={withdrawalPending === account.id_cuenta}
            onClick={() => withdrawFromAccount(account)}>
            {withdrawalPending === account.id_cuenta ? 'Procesando…' : 'Retirar de esta cuenta'}
          </button>
        </div>}
        <div className="admin-action-block">
          <h4>Estado de la cuenta</h4>
          <label>Motivo<input value={accountReasons[account.id_cuenta] || ''} maxLength={250}
            onChange={event => setAccountReasons(previous => ({ ...previous, [account.id_cuenta]: event.target.value }))}
            placeholder="Describe el motivo de la acción" required /></label>
          <div className="admin-actions">
            {account.estado !== 'CERRADA' && (account.estado === 'ACTIVA'
              ? <button className="admin-button warning" type="button" disabled={!accountReasons[account.id_cuenta]?.trim()}
                onClick={() => updateAccountState(account, 'BLOQUEADA')}>Bloquear</button>
              : <button className="admin-button secondary" type="button" disabled={!accountReasons[account.id_cuenta]?.trim()}
                onClick={() => updateAccountState(account, 'ACTIVA')}>Desbloquear</button>)}
            {account.estado !== 'CERRADA' && <button className="admin-button danger" type="button"
              disabled={Number(account.saldo) !== 0 || !accountReasons[account.id_cuenta]?.trim()}
              onClick={() => {
                if (window.confirm(`¿Cerrar la cuenta ${account.numero_cuenta}? No se borrará su historial.`)) {
                  updateAccountState(account, 'CERRADA')
                }
              }}>Cerrar cuenta</button>}
            <button className="admin-button danger" type="button"
              disabled={Number(account.saldo) !== 0 || !accountReasons[account.id_cuenta]?.trim()}
              onClick={() => deleteAccount(account)}>Eliminar permanentemente</button>
          </div>
        </div>
        <div className="admin-audit">
          <button className="admin-button secondary" type="button" onClick={() => showAccountAudit(account.id_cuenta)}>
            <History size={15} /> Ver auditoría
          </button>
          {accountAudits[account.id_cuenta] && <ul>
            {accountAudits[account.id_cuenta].map((entry, index) => (
              <li key={`${entry.creado_en}-${index}`}><strong>{entry.accion}</strong> · {entry.creado_en} · {entry.actor} · {entry.motivo}</li>
            ))}
            {!accountAudits[account.id_cuenta].length && <li>Sin acciones administrativas registradas.</li>}
          </ul>}
        </div>
      </div>
    </>}
    {showLoans && <>
      <div className="admin-section-heading"><div><h2>Solicitudes de préstamos</h2><p>Revisa el estado y los datos de cada solicitud.</p></div></div>
      {searchToolbar(filteredLoans.length, 'Buscar solicitante o estado…')}
      {filteredLoans.length ? filteredLoans.map(loan => <article className="admin-loan-row" key={loan.id_prestamo}>
      <div><strong>{loan.nombres} {loan.apellidos}</strong><p>$ {Number(loan.monto).toFixed(2)} · {loan.plazo_meses} meses</p></div>
      {statusBadge(loan.estado)}
      {['SOLICITADO', 'EN_REVISION'].includes(loan.estado) && <div className="admin-actions">
        <button className="admin-button secondary" onClick={() => decide(loan.id_prestamo, 'EN_REVISION')}>En revisión</button>
        <button className="admin-button primary" onClick={() => decide(loan.id_prestamo, 'APROBADO')}>Aprobar y abonar</button>
        <button className="admin-button danger" onClick={() => decide(loan.id_prestamo, 'RECHAZADO')}>Rechazar</button>
      </div>}
      </article>) : <p className="admin-empty">{loading ? 'Cargando solicitudes…' : 'No hay solicitudes que coincidan con la búsqueda.'}</p>}
    </>}
    {showClients && <>
      <div className="admin-metrics">
        <article className="admin-metric"><span className="metric-icon users"><Users size={19} /></span><div><small>Clientes registrados</small><strong>{clients.length}</strong></div></article>
        <article className="admin-metric"><span className="metric-icon active"><CircleCheck size={19} /></span><div><small>Clientes activos</small><strong>{activeClients}</strong></div></article>
        <article className="admin-metric"><span className="metric-icon inactive"><CircleX size={19} /></span><div><small>Otros estados</small><strong>{clients.length - activeClients}</strong></div></article>
      </div>
      <div className="admin-section-heading"><div><h2>Directorio de clientes</h2><p>Consulta perfiles y edita su información de contacto.</p></div></div>
      {searchToolbar(filteredClients.length, 'Buscar por nombre, identificación o correo…')}
      <div className="admin-table-wrap">
        <table className="admin-table">
          <thead><tr><th>Cliente</th><th>Identificación</th><th>Correo y contacto</th><th>Estado</th><th>Acción</th></tr></thead>
          <tbody>{filteredClients.map(client => <tr key={client.id_cliente}>
              <td><div className="admin-identity"><span className="admin-avatar"><UserRound size={17} /></span><div>
                <strong>{client.nombres} {client.apellidos}</strong><small>Cliente #{client.id_cliente}</small>
              </div></div></td>
              <td>{client.identificacion || '—'}</td>
              <td><span className="admin-contact"><Mail size={14} />{client.correo || 'Sin correo'}</span>
                {client.telefono && <span className="admin-contact"><Phone size={14} />{client.telefono}</span>}</td>
              <td>{statusBadge(client.estado)}</td>
              <td><button className="admin-button secondary" type="button"
                aria-haspopup="dialog" onClick={() => {
                  setClientEditError('')
                  setEditingClient(client)
                }}>
                <Pencil size={15} /> Editar
              </button></td>
            </tr>)}</tbody>
        </table>
        {!loading && filteredClients.length === 0 && <p className="admin-empty">No se encontraron clientes.</p>}
      </div>
    </>}
    {showClients && editingClient && <dialog ref={clientDialog} className="admin-client-dialog"
      aria-labelledby="edit-client-title" onClose={() => setEditingClient(null)}
      onCancel={event => { if (savingClient) event.preventDefault() }}>
      <h2 id="edit-client-title">Editar cliente</h2>
      <p>{editingClient.nombres} {editingClient.apellidos}</p>
      <form className="admin-client-edit" onSubmit={event => saveClient(event, editingClient.id_cliente)}>
        <label>Correo electrónico<input name="correo" type="email" autoFocus defaultValue={editingClient.correo} required maxLength={120} /></label>
        <label>Teléfono<input name="telefono" type="tel" defaultValue={editingClient.telefono || ''} maxLength={15} /></label>
        <label>Dirección<input name="direccion" defaultValue={editingClient.direccion || ''} maxLength={150} /></label>
        {clientEditError && <p role="alert" className="admin-message">{clientEditError}</p>}
        <div className="admin-actions">
          <button className="admin-button secondary" type="button" disabled={savingClient}
            onClick={() => clientDialog.current?.close()}>Cancelar</button>
          <button className="admin-button primary" type="submit" disabled={savingClient}>
            <Save size={15} /> {savingClient ? 'Guardando…' : 'Guardar cambios'}
          </button>
        </div>
      </form>
    </dialog>}
    {showReports && reports && <>
      <h3>Reportes</h3>
      {Object.entries(reports).map(([name, rows]) => <div key={name}><h4>{name}</h4>
        {rows.length > 0 && <table><thead><tr>{Object.keys(rows[0]).map(key => <th key={key}>{key}</th>)}</tr></thead>
          <tbody>{rows.map((row, index) => <tr key={index}>{Object.values(row).map((value, column) => <td key={column}>{value}</td>)}</tr>)}</tbody></table>}
      </div>)}
    </>}
    {showReports && !reports && <p>No se pudieron cargar los reportes.</p>}
  </section>
}
