export function isValidLocalPassword(password) {
  return Array.from(password).length >= 12
    && new TextEncoder().encode(password).length <= 72
    && !password.includes('\0')
}
