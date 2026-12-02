import { http } from './http'

export type LocationType = 'store' | 'warehouse' | 'popup'

export interface DayHours { day: number; open: string | null; close: string | null; closed: boolean }

export interface LocationAddress { address1?: string; address2?: string; city?: string; province?: string; zip?: string; phone?: string }

export interface StoreLocation {
  id: number
  name: string
  code: string
  type: LocationType
  country: string | null
  address: LocationAddress
  address_line: string
  lat: number | null
  lng: number | null
  hours: { days: DayHours[]; note: string }
  hours_text: string
  open_now: boolean | null
  timezone: string | null
  pickup_enabled: boolean
  pickup_lead_minutes: number
  pickup_instructions: string | null
  pickup_requires_stock: boolean
  show_on_locator: boolean
  ships_online: boolean
  market_ids: number[]
  priority: number
  active: boolean
  position: number
  units: number
  skus: number
  is_default: boolean
}

export interface MarketOption { id: number; name: string; countries: string[]; currency: string; enabled: boolean }

export interface CountryOption { code: string; name: string }

export interface LocatorSettings { show_counts: boolean }

export interface LocationList { data: StoreLocation[]; markets: MarketOption[]; countries: CountryOption[]; locator?: LocatorSettings }

export interface LocationStockRow {
  id: number; product_id: number; title: string; variant_title: string | null; sku: string | null
  image: string | null; available: number; total: number; price: string
}

export interface VariantLevel {
  location_id: number; name: string; code: string; type: LocationType; active: boolean
  ships_online: boolean; pickup_enabled: boolean; available: number
}

export const LOCATION_TYPES: LocationType[] = ['store', 'warehouse', 'popup']

export async function listLocations(): Promise<LocationList> {
  return (await http.get('/locations')).data
}

export type LocationInput = Omit<StoreLocation, 'id' | 'address_line' | 'hours_text' | 'open_now' | 'units' | 'skus' | 'is_default' | 'position'>

export async function saveLocation(id: number | null, body: LocationInput): Promise<StoreLocation> {
  const { data } = id ? await http.put(`/locations/${id}`, body) : await http.post('/locations', body)
  return data.data
}

/** Storefront "pick up in store" display: exact counts or in stock / low / out. */
export async function saveLocatorSettings(body: LocatorSettings): Promise<LocatorSettings> {
  return (await http.put('/locations/locator', body)).data.locator
}

export async function deleteLocation(id: number): Promise<void> {
  await http.delete(`/locations/${id}`)
}

export async function reorderLocations(ids: number[]): Promise<void> {
  await http.post('/locations/reorder', { ids })
}

export async function locationStock(id: number, q = '', inStock = false): Promise<LocationStockRow[]> {
  return (await http.get(`/locations/${id}/stock`, { params: { q, in_stock: inStock ? 1 : 0 } })).data.data
}

export async function variantLevels(variantId: number): Promise<VariantLevel[]> {
  return (await http.get(`/inventory/${variantId}/levels`)).data.data
}

export async function updateVariantLevels(variantId: number, levels: { location_id: number; available: number }[], note?: string): Promise<{ data: VariantLevel[]; inventory: number }> {
  return (await http.patch(`/inventory/${variantId}/levels`, { levels, note })).data
}

/** Monday-first week with every day present (closed when missing). */
export function fullWeek(days: DayHours[]): DayHours[] {
  return [1, 2, 3, 4, 5, 6, 0].map((d) => days.find((x) => x.day === d) ?? { day: d, open: '10:00', close: '19:00', closed: d === 0 })
}
