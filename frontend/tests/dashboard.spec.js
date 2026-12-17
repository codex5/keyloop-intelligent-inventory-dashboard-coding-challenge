import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('../src/api', () => ({
  api: {
    dealerships: vi.fn(),
    facets: vi.fn().mockResolvedValue([]),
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
