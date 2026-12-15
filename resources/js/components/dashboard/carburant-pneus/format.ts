/** Date du serveur (Y-m-d) affichée au format français (JJ/MM/AAAA) ; tiret sans date. */
export function dateFr(date: string | null): string {
    if (!date) return '—';
    const [annee, mois, jour] = date.slice(0, 10).split('-');

    return `${jour}/${mois}/${annee}`;
}
