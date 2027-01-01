/** Colours and fonts of the app: a light look with Rally Hub red. */
export const C = {
  bg: '#F4F5F8',
  card: '#FFFFFF',
  ink: '#0F172A',
  ink2: '#334155',
  mute: '#64748B',
  faint: '#94A3B8',
  line: '#E6E8EE',
  red: '#E10600',
  red2: '#FF3B2F',
  redDeep: '#B00400',
  redSoft: '#FDECEC',
  green: '#16A34A',
  greenSoft: '#E8F7EE',
  amber: '#D97706',
  amberSoft: '#FFF4DB',
  blue: '#2563EB',
  blueSoft: '#EAF1FF',
  violet: '#4F46E5',
  gold: '#F5B400',
  silver: '#A3AAB7',
  bronze: '#C2712E',
};

/**
 * The app's own font (Inter), loaded in the root layout. Every text style names it, so phones with
 * a custom system font (handwriting fonts on Samsung, for example) still show the app as designed.
 */
export const F = {
  regular: 'Inter_400Regular',
  medium: 'Inter_500Medium',
  semi: 'Inter_600SemiBold',
  bold: 'Inter_700Bold',
  heavy: 'Inter_800ExtraBold',
  black: 'Inter_900Black',
};

export const podium = (pos: number | null) => (pos === 1 ? C.gold : pos === 2 ? C.silver : pos === 3 ? C.bronze : null);

export const shadow = {
  shadowColor: '#0F172A',
  shadowOpacity: 0.07,
  shadowRadius: 12,
  shadowOffset: { width: 0, height: 4 },
  elevation: 2,
} as const;
