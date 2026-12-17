import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import LoginView from '../src/components/LoginView.vue'
import VehicleTable from '../src/components/VehicleTable.vue'
import FiltersBar from '../src/components/FiltersBar.vue'
import { tokenStore } from '../src/api'

const vehicle = (over) => ({
  id: 1, year: 2022, make: 'Ford', model: 'Focus', trim: 'SE', vin: 'VIN1', list_price: 15000,
  stocked_on: '2026-01-01', status: 'AVAILABLE', days_in_stock: 10, is_aging: false, current_action: null, ...over,
})

describe('VehicleTable', () => {
  it('highlights aging stock and only offers "Log action" for it', () => {
    const w = mount(VehicleTable, {
      props: { vehicles: [vehicle({ id: 1 }), vehicle({ id: 2, days_in_stock: 120, is_aging: true })] },
    })
    const rows = w.findAll('[data-test=row]')
    expect(rows[0].classes()).not.toContain('aging')
    expect(rows[0].find('[data-test=log]').exists()).toBe(false)
    expect(rows[1].classes()).toContain('aging')
    expect(rows[1].find('[data-test=aging-badge]').text()).toBe('Aging')
    expect(rows[1].text()).toContain('None yet')
  })

  it('emits the vehicle when "Log action" is clicked', async () => {
    const v = vehicle({ is_aging: true })
    const w = mount(VehicleTable, { props: { vehicles: [v] } })
    await w.find('[data-test=log]').trigger('click')
    expect(w.emitted('log-action')[0]).toEqual([v])
  })

  it('shows the current action label', () => {
    const w = mount(VehicleTable, {
      props: { vehicles: [vehicle({ is_aging: true, current_action: { status: 'SEND_TO_AUCTION' } })] },
    })
    expect(w.text()).toContain('Send to auction')
  })
})

describe('FiltersBar', () => {
  it('lists models for the chosen make and clears the model when the make changes', async () => {
    const facets = [{ make: 'Ford', models: ['Focus', 'Kuga'], count: 3 }, { make: 'Kia', models: ['Niro'], count: 1 }]
    const w = mount(FiltersBar, {
      props: { facets, modelValue: { make: 'Ford', model: 'Kuga', sort: 'age_desc', aging: false } },
    })
    expect(w.find('[data-test=model]').findAll('option').map((o) => o.text())).toEqual(['Any', 'Focus', 'Kuga'])
    await w.find('[data-test=make]').setValue('Kia')
    expect(w.emitted('update:modelValue')[0][0]).toMatchObject({ make: 'Kia', model: '' })
  })
})

describe('FiltersBar loading state', () => {
  const props = { facets: [], modelValue: { make: '', model: '', sort: 'age_desc', aging: false } }

  it('shows a spinner and disables Apply while loading', () => {
    const w = mount(FiltersBar, { props: { ...props, loading: true } })
    const btn = w.find('[data-test=apply]')
    expect(btn.attributes('disabled')).toBeDefined()
    expect(btn.text()).toBe('Applying…')
    expect(w.find('[data-test=apply-spinner]').exists()).toBe(true)
  })

  it('does not emit apply again while loading', async () => {
    const w = mount(FiltersBar, { props: { ...props, loading: true } })
    await w.find('form').trigger('submit')
    expect(w.emitted('apply')).toBeUndefined()
  })

  it('shows a plain Apply button when idle', () => {
    const w = mount(FiltersBar, { props })
    expect(w.find('[data-test=apply]').text()).toBe('Apply')
    expect(w.find('[data-test=apply-spinner]').exists()).toBe(false)
  })
})

describe('LoginView', () => {
  beforeEach(() => {
    sessionStorage.clear()
    globalThis.fetch = vi.fn()
  })

  it('stores the token and emits the user on success', async () => {
    fetch.mockResolvedValue(new Response(JSON.stringify({ access_token: 'tok', user: { id: 1 } }), { status: 200, headers: { 'content-type': 'application/json' } }))
    const w = mount(LoginView)
    await w.find('[data-test=email]').setValue('a@b.c')
    await w.find('[data-test=password]').setValue('pw')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(tokenStore.get()).toBe('tok')
    expect(w.emitted('signed-in')[0]).toEqual([{ id: 1 }])
  })

  it('shows the error and clears the password on failure', async () => {
    fetch.mockResolvedValue(new Response(JSON.stringify({ detail: 'Email or password is incorrect.' }), { status: 401, headers: { 'content-type': 'application/problem+json' } }))
    const w = mount(LoginView)
    await w.find('[data-test=email]').setValue('a@b.c')
    await w.find('[data-test=password]').setValue('wrong')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(w.find('[data-test=error]').text()).toBe('Email or password is incorrect.')
    expect(w.find('[data-test=password]').element.value).toBe('')
    expect(tokenStore.get()).toBeNull()
  })

  it('shows why the user was signed out', () => {
    const w = mount(LoginView, { props: { message: 'You have been logged out.' } })
    expect(w.find('[data-test=message]').text()).toBe('You have been logged out.')
  })
})
