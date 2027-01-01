export const C = {
  bg: '#F2F3F7',
  card: '#FFFFFF',
  ink: '#0F172A',
  mute: '#64748B',
  faint: '#94A3B8',
  line: '#E5E7EB',
  red: '#E10600',
  redSoft: '#FDECEC',
  dark: '#0B0F19',
  dark2: '#151B2B',
  green: '#16A34A',
  greenSoft: '#E8F7EE',
  amber: '#D97706',
  amberSoft: '#FFF4DB',
  blue: '#2563EB',
  gold: '#F5B400',
  silver: '#9CA3AF',
  bronze: '#C2712E',
};

export const podium = (pos: number | null) => (pos === 1 ? C.gold : pos === 2 ? C.silver : pos === 3 ? C.bronze : null);
