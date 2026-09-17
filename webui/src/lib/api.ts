export type StorefrontCatalog = {
  restaurant: {
    id: string
    name: string
    slug: string
    phone: string
    currency: string
    currencyLabel: string
    address: string
    rating: number
    isOpen: boolean
    imageUrl: string
    heroImageUrl: string
    deliveryFee: number
    minOrder: number
    bankDetails: {
      bankName: string
      accountTitle: string
      accountNumber: string
      iban: string
    }
  }
  categories: Array<{
    id: string
    name: string
    itemCount: number
  }>
  products: Array<{
    id: string
    categoryId: string
    name: string
    description: string
    price: number
    imageUrl: string
    badge?: string | null
    variations?: string[] | null
    variants?: Array<{ id: string; name: string; price: number }>
    addOns?: Array<{ id: string; name: string; price: number }>
  }>
  deals: Array<{
    id: string
    title: string
    description: string
    price?: number
    originalPrice?: number
    badge?: string
    imageUrl: string
    products?: Array<{
      id: string
      name: string
      quantity?: number
    }>
  }>
}

const API_BASE = import.meta.env.VITE_API_URL || "http://127.0.0.1:8000/api/v1/storefront"

export async function fetchStorefrontMenu(slug: string): Promise<StorefrontCatalog> {
  const res = await fetch(`${API_BASE}/${slug}/menu`)
  if (!res.ok) {
    throw new Error(`Failed to load store catalog (${res.status})`)
  }
  const json = await res.json()
  return json.data
}
