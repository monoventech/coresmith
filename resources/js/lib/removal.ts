export type Removal = {
    address: string
    servers: number
    other_teams: string[]
    this_machine_apps: boolean
    this_machine_services: boolean
    database: string
    database_name: string | null
    two_factor: boolean
    helper: boolean
    installer: string
}
