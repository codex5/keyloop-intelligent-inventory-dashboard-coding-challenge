import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('../src/api', () => ({
  api: {
    dealerships: vi.fn(),
    facets: vi.fn().mockResolvedValue([{ make: 'Ford', models: ['Focus'], count: 2 }]),
    summary: vi.fn().mockResolvedValue(null),
    vehicles: vi.fn().mockResolvedValue({ items: [], total: 0, page: 1, page_size: 15 }),
  },
}))

import { api } from '../src/api'
import DashboardView from '../src/components/DashboardView.vue'

const user = { display_name: 'Pat', role: 'MANAGER' }

async function mountWith(dealerships) {
  api.dealerships.mockResolvedValue(dealerships)
  const w = mount(DashboardView, { props: { user } })
  await flushPromises()
  return w
}

describe('DashboardView dealership picker', () => {
  beforeEach(() => vi.clearAllMocks())

  it('shows the label then the dropdown on one line when there are several dealerships', async () => {
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }, { id: 2, name: 'Northside Motors' }])
    const picker = w.find('[data-test=dealership-picker]')
    expect(picker.exists()).toBe(true)
    expect(picker.classes()).toContain('dealer-picker')
    expect(picker.text().startsWith('Dealership')).toBe(true)
    expect(picker.element.lastElementChild.tagName).toBe('SELECT')
    expect(w.findAll('[data-test=dealership] option').map((o) => o.text())).toEqual(['Riverside Auto Group', 'Northside Motors'])
  })

  it('switches dealership when another one is picked', async () => {
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }, { id: 2, name: 'Northside Motors' }])
    expect(api.facets).toHaveBeenLastCalledWith(1)
    await w.find('[data-test=dealership]').setValue('2')
    await flushPromises()
    expect(api.facets).toHaveBeenLastCalledWith(2)
  })

  it('hides the picker when the account has only one dealership, and still loads it', async () => {
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }])
    expect(w.find('[data-test=dealership-picker]').exists()).toBe(false)
    expect(w.find('[data-test=dealership]').exists()).toBe(false)
    expect(api.vehicles).toHaveBeenCalledWith(1, expect.any(Object))
  })

  it('hides the picker when there are no dealerships', async () => {
    const w = await mountWith([])
    expect(w.find('[data-test=dealership-picker]').exists()).toBe(false)
    expect(w.text()).toContain('You have no dealerships assigned.')
  })
})

describe('DashboardView summary tiles', () => {
  beforeEach(() => vi.clearAllMocks())

  it('loads the unfiltered summary first, then the filtered one when filters are applied', async () => {
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }])
    expect(api.summary).toHaveBeenLastCalledWith(1, {})

    await w.find('[data-test=make]').setValue('Ford')
    await w.find('[data-test=aging]').setValue(true)
    await w.find('form.filters').trigger('submit')
    await flushPromises()

    expect(api.summary).toHaveBeenLastCalledWith(1, { make: 'Ford', aging: 'true' })
    expect(api.vehicles).toHaveBeenLastCalledWith(1, expect.objectContaining({ make: 'Ford', aging: 'true', page: 1 }))
  })

  it('shows the filtered figures in the tiles', async () => {
    api.summary.mockResolvedValueOnce({ total_vehicles: 40, aging_vehicles: 9, aging_without_action: 5, aging_threshold_days: 90 })
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }])
    expect(w.find('[data-test=aging-count]').text()).toBe('9')

    api.summary.mockResolvedValueOnce({ total_vehicles: 3, aging_vehicles: 2, aging_without_action: 1, aging_threshold_days: 90 })
    await w.find('[data-test=make]').setValue('Ford')
    await w.find('form.filters').trigger('submit')
    await flushPromises()
    expect(w.find('[data-test=aging-count]').text()).toBe('2')
    expect(w.find('[data-test=no-action-count]').text()).toBe('1')
  })

  it('does not reload the summary when only the page changes', async () => {
    api.vehicles.mockResolvedValue({ items: [], total: 40, page: 1, page_size: 15 })
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }])
    const calls = api.summary.mock.calls.length
    await w.findAll('.pager button')[1].trigger('click')
    await flushPromises()
    expect(api.summary.mock.calls.length).toBe(calls)
    expect(api.vehicles).toHaveBeenLastCalledWith(1, expect.objectContaining({ page: 2 }))
  })

  it('shows the loading indicator until both the summary and the list are back', async () => {
    const w = await mountWith([{ id: 1, name: 'Riverside Auto Group' }])
    let finish
    api.vehicles.mockReturnValueOnce(new Promise((r) => { finish = r }))
    await w.find('form.filters').trigger('submit')
    await flushPromises()
    expect(w.find('[data-test=apply-spinner]').exists()).toBe(true)
    expect(w.find('[data-test=apply]').attributes('disabled')).toBeDefined()
    finish({ items: [], total: 0, page: 1, page_size: 15 })
    await flushPromises()
    expect(w.find('[data-test=apply-spinner]').exists()).toBe(false)
  })
})

describe('DashboardView auto-refresh', () => {
  const one = [{ id: 1, name: 'Riverside Auto Group' }]
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
  })
  afterEach(() => vi.useRealTimers())

  it('offers Off, 5s, 10s, 20s, every minute and every 10 minutes, Off by default', async () => {
    const w = await mountWith(one)
    const opts = w.findAll('[data-test=refresh] option')
    expect(opts.map((o) => o.text())).toEqual(['Off', '5s', '10s', '20s', 'Every minute', 'Every 10 minutes'])
    expect(opts.map((o) => o.element.value)).toEqual(['0', '5', '10', '20', '60', '600'])
    expect(w.find('[data-test=refresh]').element.value).toBe('0')
    const calls = api.summary.mock.calls.length
    vi.advanceTimersByTime(60 * 60 * 1000)
    await flushPromises()
    expect(api.summary.mock.calls.length).toBe(calls)
  })

  it('reloads the tiles and the list on every tick, and stops when set back to Off', async () => {
    const w = await mountWith(one)
    await w.find('[data-test=refresh]').setValue('5')
    const before = api.summary.mock.calls.length
    vi.advanceTimersByTime(5000)
    await flushPromises()
    expect(api.summary.mock.calls.length).toBe(before + 1)
    for (let i = 0; i < 2; i++) {
      vi.advanceTimersByTime(5000)
      await flushPromises()
    }
    expect(api.summary.mock.calls.length).toBe(before + 3)
    expect(w.find('[data-test=last-updated]').text()).toMatch(/^Updated /)

    await w.find('[data-test=refresh]').setValue('0')
    vi.advanceTimersByTime(60000)
    await flushPromises()
    expect(api.summary.mock.calls.length).toBe(before + 3)
  })

  it('remembers the choice in this browser', async () => {
    const w = await mountWith(one)
    await w.find('[data-test=refresh]').setValue('600')
    expect(localStorage.getItem('smart-inventory.refresh-seconds')).toBe('600')
    w.unmount()
    const again = await mountWith(one)
    expect(again.find('[data-test=refresh]').element.value).toBe('600')
  })

  it('refreshes with the applied filters, not edits that were not applied yet', async () => {
    const w = await mountWith(one)
    await w.find('[data-test=make]').setValue('Ford')
    await w.find('form.filters').trigger('submit')
    await flushPromises()
    await w.find('[data-test=aging]').setValue(true) // changed but not applied
    await w.find('[data-test=refresh]').setValue('10')
    vi.advanceTimersByTime(10000)
    await flushPromises()
    expect(api.summary).toHaveBeenLastCalledWith(1, { make: 'Ford' })
  })

  it('skips ticks while the tab is hidden', async () => {
    const w = await mountWith(one)
    await w.find('[data-test=refresh]').setValue('5')
    const before = api.summary.mock.calls.length
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true)
    vi.advanceTimersByTime(20000)
    await flushPromises()
    expect(api.summary.mock.calls.length).toBe(before)
    hidden.mockRestore()
  })

  it('updates the make counts in the dropdown together with the tiles', async () => {
    api.facets.mockResolvedValueOnce([{ make: 'Skoda', models: ['Fabia'], count: 56 }])
    const w = await mountWith(one)
    const makeOptions = () => w.findAll('[data-test=make] option').map((o) => o.text())
    expect(makeOptions()).toContain('Skoda (56)')

    api.facets.mockResolvedValueOnce([{ make: 'Skoda', models: ['Fabia'], count: 57 }])
    await w.find('[data-test=refresh]').setValue('5')
    vi.advanceTimersByTime(5000)
    await flushPromises()
    expect(makeOptions()).toContain('Skoda (57)')

    api.facets.mockResolvedValueOnce([{ make: 'Skoda', models: ['Fabia'], count: 58 }])
    await w.find('form.filters').trigger('submit')
    await flushPromises()
    expect(makeOptions()).toContain('Skoda (58)')
  })
})
