import { useBrand } from './brand'

/** The sign of the product until a super admin uploads another: a comb, drawn in one colour. */
export const Comb = ({ size = 28, className }: { size?: number; className?: string }) => (
  <svg viewBox="0 0 32 32" width={size} height={size} className={className} aria-hidden fill="currentColor">
    <path d="M3 7.5A3.5 3.5 0 0 1 6.5 4h19A3.5 3.5 0 0 1 29 7.5V13H3zM3 15h2.6v11.7a1.3 1.3 0 0 1-2.6 0zM7.68 15h2.6v9.7a1.3 1.3 0 0 1-2.6 0zM12.36 15h2.6v9.7a1.3 1.3 0 0 1-2.6 0zM17.04 15h2.6v9.7a1.3 1.3 0 0 1-2.6 0zM21.72 15h2.6v9.7a1.3 1.3 0 0 1-2.6 0zM26.4 15H29v11.7a1.3 1.3 0 0 1-2.6 0z" />
  </svg>
)

/** Name and logo as they are set now. On berry it is the light-on-dark logo. */
export function Logo({ dark, short }: { dark?: boolean; short?: boolean }) {
  const { brand, name } = useBrand()
  const picture = short ? brand.pictures.icon : dark ? brand.pictures.dark : brand.pictures.light
  if (picture) return <img src={picture} alt={name} className={short ? 'size-8 object-contain' : 'h-9 max-w-44 object-contain object-left'} />
  return <span className="flex items-center gap-2.5"><Comb size={26} className={dark ? 'text-white' : 'text-brand'} />{!short && <span className="narrow text-lg leading-tight font-bold">{name}</span>}</span>
}
