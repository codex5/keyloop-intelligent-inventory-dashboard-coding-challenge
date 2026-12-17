import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError, setUnauthorizedHandler, tokenStore } from '../src/api'

function respond(status, body, type = 'application/json') {
  return Promise.resolve(new Response(body === null ? null : JSON.stringify(body), { status, headers: { 'content-type': type } }))
}

describe('api client', () => {
  beforeEach(() => {
    sessionStorage.clear()
    globalThis.fetch = vi.fn()
  })
  afterEach(() => vi.restoreAllMocks())

  it('sends the bearer token when signed in', async () => {
    tokenStore.set('abc')
    fetch.mockReturnValue(respond(200, []))
    await api.dealerships()
    expect(fetch.mock.calls[0][1].headers.Authorization).toBe('Bearer abc')
  })

  it('passes filters to the summary, and none when there are none', async () => {
    fetch.mockImplementation(() => respond(200, {}))
    await api.summary(3, { make: 'Ford', aging: 'true' })
    await api.summary(3)
    expect(fetch.mock.calls[0][0]).toBe('/api/v1/dealerships/3/summary?make=Ford&aging=true')
    expect(fetch.mock.calls[1][0]).toBe('/api/v1/dealerships/3/summary')
  })

  it('sends no Authorization header when signed out', async () => {
    fetch.mockReturnValue(respond(200, []))
    await api.dealerships()
    expect(fetch.mock.calls[0][1].headers.Authorization).toBeUndefined()
  })

  it('on 401 clears the token and tells the app to show the login screen', async () => {
    tokenStore.set('expired')
    const handler = vi.fn()
    setUnauthorizedHandler(handler)
    fetch.mockReturnValue(respond(401, { title: 'Unauthorized', detail: 'Log in again.' }, 'application/problem+json'))
    await expect(api.me()).rejects.toBeInstanceOf(ApiError)
    expect(tokenStore.get()).toBeNull()
    expect(handler).toHaveBeenCalledOnce()
  })

  it('a failed login does not trigger the signed-out handler', async () => {
    const handler = vi.fn()
    setUnauthorizedHandler(handler)
    fetch.mockReturnValue(respond(401, { detail: 'Email or password is incorrect.' }))
    await expect(api.login('a@b.c', 'x')).rejects.toThrow('Email or password is incorrect.')
    expect(handler).not.toHaveBeenCalled()
  })

  it('shows validation errors from problem+json', async () => {
    fetch.mockReturnValue(respond(422, { title: 'Validation failed', errors: { status: ['The selected status is invalid.'] } }))
    await expect(api.logAction(1, 2, { status: 'X' })).rejects.toThrow('The selected status is invalid.')
  })

  it('sends the Idempotency-Key when logging an action', async () => {
    fetch.mockReturnValue(respond(201, { id: 1 }))
    await api.logAction(1, 2, { status: 'WHOLESALE' }, 'key-1')
    const [url, init] = fetch.mock.calls[0]
    expect(url).toBe('/api/v1/dealerships/1/vehicles/2/actions')
    expect(init.headers['Idempotency-Key']).toBe('key-1')
    expect(JSON.parse(init.body)).toEqual({ status: 'WHOLESALE' })
  })

  it('logout handles 204 No Content', async () => {
    tokenStore.set('abc')
    fetch.mockReturnValue(Promise.resolve(new Response(null, { status: 204 })))
    await expect(api.logout()).resolves.toBeNull()
  })
})
