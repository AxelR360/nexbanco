import { apiFetch } from '../api'
import { useState, useEffect, useRef } from 'react'
import { ArrowLeftRight, CreditCard, HandCoins, Home, WalletCards, Users, FileText } from 'lucide-react'

function getOperationReference(storageKey, requestData, currentReference) {
  if (currentReference.current?.requestData === requestData) return currentReference.current
  let saved
  try {
    saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null')
  } catch {
    sessionStorage.removeItem(storageKey)
  }
  const reference = saved?.requestData === requestData
    ? saved
    : { requestData, id: crypto.randomUUID() }
  currentReference.current = reference
  sessionStorage.setItem(storageKey, JSON.stringify(reference))
  return reference
}

export function useDashboardController(user, onLogout) {
  const [active, setActive] = useState('Inicio')
  const [menuOpen, setMenuOpen] = useState(false)
  const [toast, setToast] = useState('')
  const [notifications, setNotifications] = useState([
    {
      id: 'bienvenida',
      message: 'Sesión iniciada correctamente',
      detail: 'Tu resumen bancario está disponible',
      read: false,
      createdAt: new Date().toISOString(),
    },
  ])
  const [cuentas, setCuentas] = useState([])
  const [tarjetas, setTarjetas] = useState([])
  const [movimientos, setMovimientos] = useState([])
  const [prestamos, setPrestamos] = useState([])
  const [showTransferModal, setShowTransferModal] = useState(false)
  const [showLoanModal, setShowLoanModal] = useState(false)
  const [showDepositModal, setShowDepositModal] = useState(false)
  const [showWithdrawModal, setShowWithdrawModal] = useState(false)
  const [showCreateAccountModal, setShowCreateAccountModal] = useState(false)
  const referenciaTransferencia = useRef(null)
  const referenciaDeposito = useRef(null)
  const referenciaRetiro = useRef(null)
  const enviandoTransferencia = useRef(false)

  const notify = (message) => {
    setToast(message)
    setNotifications(previous => [
      {
        id: `${Date.now()}-${Math.random().toString(36).slice(2)}`,
        message,
        detail: 'Actividad reciente de tu cuenta',
        read: false,
        createdAt: new Date().toISOString(),
      },
      ...previous,
    ].slice(0, 20))
    window.clearTimeout(window.__nexoToastTimer)
    window.__nexoToastTimer = window.setTimeout(() => setToast(''), 3500)
  }

  const markNotificationsRead = () => {
    setNotifications(previous => previous.map(notification => ({ ...notification, read: true })))
  }

  const refreshData = async () => {
    try {
      const resCuentas = await apiFetch('/api/v1/cuentas/mias')
      const dataCuentas = await resCuentas.json()
      if (!resCuentas.ok || !dataCuentas.success || !Array.isArray(dataCuentas.data)) {
        throw new Error(dataCuentas.message || 'No se pudieron cargar las cuentas')
      }
      setCuentas(dataCuentas.data)

      if (dataCuentas.data.length) {
        const firstId = dataCuentas.data[0].id_cuenta
        const resMovimientos = await apiFetch(`/api/v1/cuentas/${firstId}/movimientos`)
        const dataMovimientos = await resMovimientos.json()
        if (!resMovimientos.ok || !dataMovimientos.success || !Array.isArray(dataMovimientos.data)) {
          throw new Error(dataMovimientos.message || 'No se pudieron cargar los movimientos')
        }
        setMovimientos(dataMovimientos.data)
      } else {
        setMovimientos([])
      }

      const resTarjetas = await apiFetch('/api/v1/tarjetas/mias')
      const dataTarjetas = await resTarjetas.json()
      if (!resTarjetas.ok || !dataTarjetas.success || !Array.isArray(dataTarjetas.data)) {
        throw new Error(dataTarjetas.message || 'No se pudieron cargar las tarjetas')
      }
      setTarjetas(dataTarjetas.data)

      const resPrestamos = await apiFetch('/api/v1/prestamos')
      const dataPrestamos = await resPrestamos.json()
      if (!resPrestamos.ok || !dataPrestamos.success || !Array.isArray(dataPrestamos.data)) {
        throw new Error(dataPrestamos.message || 'No se pudieron cargar los préstamos')
      }
      setPrestamos(dataPrestamos.data)
    } catch (error) {
      notify(`No se pudieron actualizar los datos: ${error.message || 'error de conexión'}`)
    }
  }

  useEffect(() => {
    refreshData()
  }, [])

  const navigation = user.rol === 'CLIENTE' ? [
    { label: 'Inicio', icon: Home },
    { label: 'Mis cuentas', icon: WalletCards },
    { label: 'Transferencias', icon: ArrowLeftRight },
    { label: 'Retiros', icon: HandCoins },
    { label: 'Tarjetas', icon: CreditCard },
    { label: 'Préstamos', icon: HandCoins },
  ] : user.rol === 'SUPERADMIN' ? [
    { label: 'Inicio', icon: Home },
    { label: 'Administrar Cuentas', icon: WalletCards },
    { label: 'Gestión Usuarios', icon: Users },
    { label: 'Gestión Clientes', icon: Users },
    { label: 'Evaluar Préstamos', icon: FileText },
    { label: 'Reportes', icon: FileText },
  ] : [
    { label: 'Inicio', icon: Home },
    { label: 'Gestión Clientes', icon: Users },
    { label: 'Cuentas & Depósitos', icon: WalletCards },
    { label: 'Evaluar Préstamos', icon: FileText },
    ...(user.rol === 'ADMIN' ? [{ label: 'Reportes', icon: FileText }] : []),
  ]

  const selectSection = (section) => {
    setActive(section)
    setMenuOpen(false)
  }

  const executeTransfer = async ({ origenId, destinoId, monto, descripcion }) => {
    if (enviandoTransferencia.current) return false
    const requestData = JSON.stringify([origenId, destinoId, monto, descripcion])
    const operation = getOperationReference(`banco_transferencia_idempotency_${user.id_usuario}`, requestData, referenciaTransferencia)
    enviandoTransferencia.current = true
    try {
      const response = await apiFetch('/api/v1/movimientos/transferencia', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Idempotency-Key': operation.id,
        },
        body: JSON.stringify({
          referencia: operation.id,
          id_cuenta_origen: origenId,
          id_cuenta_destino: destinoId,
          monto: String(monto).trim(),
          descripcion: descripcion || 'Transferencia inmediata',
        }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'Error en la transferencia')
      notify(`✅ Transferencia exitosa. Ref: ${result.data.referencia.substring(0, 8)}`)
      referenciaTransferencia.current = null
      sessionStorage.removeItem(`banco_transferencia_idempotency_${user.id_usuario}`)
      setShowTransferModal(false)
      await refreshData()
      return true
    } catch (error) {
      notify(`❌ ${error.message}`)
      return false
    } finally {
      enviandoTransferencia.current = false
    }
  }

  const executeDeposit = async ({ cuentaId, monto, descripcion }) => {
    const requestData = JSON.stringify([cuentaId, monto, descripcion])
    const operation = getOperationReference(`banco_deposito_idempotency_${user.id_usuario}`, requestData, referenciaDeposito)
    try {
      const response = await apiFetch('/api/v1/movimientos/deposito', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Idempotency-Key': operation.id,
        },
        body: JSON.stringify({
          id_cuenta: cuentaId,
          monto: String(monto).trim(),
          descripcion: descripcion || 'Depósito en efectivo',
        }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'Error en el depósito')
      notify(`✅ Depósito de $${Number(monto).toFixed(2)} acreditado correctamente`)
      referenciaDeposito.current = null
      sessionStorage.removeItem(`banco_deposito_idempotency_${user.id_usuario}`)
      setShowDepositModal(false)
      await refreshData()
      return true
    } catch (error) {
      notify(`❌ ${error.message}`)
      return false
    }
  }

  const executeWithdrawal = async ({ cuentaId, monto, descripcion }) => {
    const requestData = JSON.stringify([cuentaId, monto, descripcion])
    const storageKey = `banco_retiro_idempotency_${user.id_usuario}`
    const operation = getOperationReference(storageKey, requestData, referenciaRetiro)
    try {
      const response = await apiFetch('/api/v1/movimientos/retiro', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Idempotency-Key': operation.id,
        },
        body: JSON.stringify({
          id_cuenta: cuentaId,
          monto: String(monto).trim(),
          descripcion: descripcion || 'Retiro personal',
        }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'Error en el retiro')
      notify(`Retiro de $${Number(monto).toFixed(2)} realizado correctamente`)
      referenciaRetiro.current = null
      sessionStorage.removeItem(storageKey)
      setShowWithdrawModal(false)
      await refreshData()
      return true
    } catch (error) {
      notify(`No se pudo completar el retiro: ${error.message}`)
      return false
    }
  }

  const executeCreateAccount = async ({ tipo }) => {
    try {
      const response = await apiFetch('/api/v1/cuentas', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id_cliente: user.id_cliente, tipo: tipo || 'AHORROS', moneda: 'USD' }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'Error al abrir la cuenta')
      notify(`✅ Cuenta creada exitosamente: ${result.data?.numero_cuenta || ''}`)
      setShowCreateAccountModal(false)
      await refreshData()
      return true
    } catch (error) {
      notify(`❌ ${error.message}`)
      return false
    }
  }

  const solicitarCredito = async () => {
    try {
      const response = await apiFetch('/api/v1/tarjetas/solicitudes/credito', { method: 'POST' })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'No se pudo evaluar la solicitud')
      notify(result.message)
      await refreshData()
    } catch (error) {
      notify(error.message)
    }
  }

  const toggleCardStatus = async (idTarjeta, currentEstado) => {
    const estado = currentEstado === 'ACTIVA' ? 'BLOQUEADA' : 'ACTIVA'
    try {
      const response = await apiFetch(`/api/v1/tarjetas/${idTarjeta}/estado`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ estado }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'No se pudo actualizar la tarjeta')
      notify(`Tarjeta actualizada a ${estado}`)
      await refreshData()
    } catch (error) {
      notify(`Error: ${error.message}`)
    }
  }

  const requestLoan = async ({ monto, plazo }) => {
    try {
      const response = await apiFetch('/api/v1/prestamos', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ monto: String(monto).trim(), plazo_meses: parseInt(plazo, 10) }),
      })
      const result = await response.json()
      if (!response.ok || !result.success) throw new Error(result.message || 'Error al solicitar el préstamo')
      notify('✅ Solicitud de préstamo enviada (Estado: SOLICITADO)')
      setShowLoanModal(false)
      await refreshData()
    } catch (error) {
      notify(`❌ Error: ${error.message}`)
    }
  }

  return {
    user,
    active,
    menuOpen,
    setMenuOpen,
    toast,
    notifications,
    markNotificationsRead,
    navigation,
    notify,
    selectSection,
    cuentas,
    tarjetas,
    movimientos,
    prestamos,
    showTransferModal,
    setShowTransferModal,
    showLoanModal,
    setShowLoanModal,
    showDepositModal,
    setShowDepositModal,
    showWithdrawModal,
    setShowWithdrawModal,
    showCreateAccountModal,
    setShowCreateAccountModal,
    executeTransfer,
    executeDeposit,
    executeWithdrawal,
    executeCreateAccount,
    solicitarCredito,
    toggleCardStatus,
    requestLoan,
    refreshData,
    onLogout,
  }
}
