/** "3 dias", "5 horas", "20 min": how long an order has been overdue, from the minutes the API computed (BR-WO-14), not from the clock of the device. */
export function overdueText(minutes: number): string {
  if (minutes >= 2 * 24 * 60) return `${Math.floor(minutes / (24 * 60))} dias`;
  if (minutes >= 24 * 60) return "1 dia";
  if (minutes >= 2 * 60) return `${Math.floor(minutes / 60)} horas`;
  if (minutes >= 60) return "1 hora";
  return `${Math.max(1, minutes)} min`;
}
