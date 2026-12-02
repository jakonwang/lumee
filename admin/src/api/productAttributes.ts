import { http } from './http'
import type { AttributeType, ProductAttribute, ProductImage } from './products'

export interface AttributeLibrary {
  data: ProductAttribute[]
  types: Record<AttributeType, string>
  /** code => label (CE, FCC, RoHS…) */
  certifications: Record<string, string>
}

export type AttributeInput = Partial<Omit<ProductAttribute, 'id' | 'products_count'>>

export async function listAttributes(): Promise<AttributeLibrary> {
  return (await http.get('/product-attributes')).data
}

export async function saveAttribute(id: number | null, body: AttributeInput): Promise<ProductAttribute> {
  const { data } = id ? await http.put(`/product-attributes/${id}`, body) : await http.post('/product-attributes', body)
  return data.data
}

export async function deleteAttribute(id: number): Promise<void> {
  await http.delete(`/product-attributes/${id}`)
}

export async function reorderAttributes(ids: number[]): Promise<void> {
  await http.post('/product-attributes/reorder', { ids })
}

/** A YouTube / Vimeo video for the gallery (attached when the product is saved) */
export async function addVideo(url: string, posterId?: number | null): Promise<ProductImage> {
  return (await http.post('/uploads/videos', { url, poster_id: posterId ?? null })).data.data
}

export interface SpecExtraction {
  specs: { attribute_id: number; name: string; value: string }[]
  highlights: string[]
  materials: string | null
  care: string | null
  certifications: string[]
}

/** AI reads the specs from the description / supplier page — a proposal, nothing is saved */
export async function extractSpecs(productId: number): Promise<SpecExtraction> {
  return (await http.post(`/products/${productId}/specs/extract`)).data.data
}
