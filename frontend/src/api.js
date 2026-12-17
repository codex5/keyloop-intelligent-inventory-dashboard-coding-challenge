// Thin client for the Smart Inventory API. Keeps the bearer token and turns
// problem+json errors into Error objects with a readable message.

const TOKEN_KEY = 'si_token'
let onUnauthorized = () => {}

// sessionStorage: the token is gone when the tab closes. A production web app would
// prefer an HttpOnly, SameSite cookie so scripts cannot read the token at all.
export const tokenStore = {
  get: () => sessionStorage.getItem(TOKEN_KEY),
  set: (t) => sessionStorage.setItem(TOKEN_KEY, t),
  clear: () => sessionStorage.removeItem(TOKEN_KEY),
}

/** Called when the API says the token is missing, expired or revoked. */
export function setUnauthorizedHandler(fn) {
  onUnauthorized = fn
}

export class ApiError extends Error {
  constructor(status, problem) {
    super(messageFor(status, problem))
    this.status = status
    this.problem = problem
  }
}

function messageFor(status, problem) {
  if (problem?.errors) {
    return Object.values(problem.errors).flat().join(' ')
  }
  return problem?.detail || problem?.title || `Request failed (${status})`
}

export async function request(path, { method = 'GET', body, headers = {} } = {}) {
  const h = { Accept: 'application/json', ...headers }
  const token = tokenStore.get()
  if (token) h.Authorization = `Bearer ${token}`
  if (body !== undefined) h['Content-Type'] = 'application/json'

  const res = await fetch(path, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) })
  const isJson = (res.headers.get('content-type') || '').includes('json')
  const data = res.status === 204 ? null : isJson ? await res.json() : null

  if (res.status === 401 && !path.endsWith('/auth/login')) {
    tokenStore.clear()
    onUnauthorized()
  }
  if (!res.ok) throw new ApiError(res.status, data)
  return data
}

const base = (d) => `/api/v1/dealerships/${d}`

export const api = {
  login: (email, password) => request('/api/v1/auth/login', { method: 'POST', body: { email, password } }),
  logout: () => request('/api/v1/auth/logout', { method: 'POST' }),
  me: () => request('/api/v1/auth/me'),
  dealerships: () => request('/api/v1/dealerships'),
  summary: (d, params = {}) => {
    const q = new URLSearchParams(params).toString()
    return request(`${base(d)}/summary${q ? `?${q}` : ''}`)
  },
  facets: (d) => request(`${base(d)}/facets`),
  vehicles: (d, params) => request(`${base(d)}/vehicles?${new URLSearchParams(params)}`),
  vehicle: (d, v) => request(`${base(d)}/vehicles/${v}`),
  actions: (d, v) => request(`${base(d)}/vehicles/${v}/actions`),
  logAction: (d, v, body, idempotencyKey) =>
    request(`${base(d)}/vehicles/${v}/actions`, {
      method: 'POST',
      body,
      headers: idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {},
    }),
}
