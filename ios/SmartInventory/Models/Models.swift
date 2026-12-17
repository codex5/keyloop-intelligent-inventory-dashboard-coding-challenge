import Foundation

// Types that mirror the JSON of the Laravel API (backend/app/Http/Resources and
// backend/app/Services/InventoryService.php). Keys are snake_case on the wire; the
// decoder converts them (see APIClient.decoder).

struct User: Codable, Sendable, Equatable {
    let id: Int
    let email: String
    let displayName: String
    let role: String
    let dealershipIds: [Int]

    var roleLabel: String { role == "GROUP_ADMIN" ? "Group admin" : "Manager" }
}

struct LoginResponse: Codable, Sendable {
    let accessToken: String
    let tokenType: String
    let expiresAt: Date
    let user: User
}

struct Dealership: Codable, Sendable, Identifiable, Hashable {
    let id: Int
    let name: String
}

struct VehicleAction: Codable, Sendable, Identifiable, Equatable {
    let id: Int
    let vehicleId: Int
    let status: ActionStatus
    let note: String?
    let createdBy: String
    let createdAt: Date
    let daysInStockAtAction: Int
}

struct Vehicle: Codable, Sendable, Identifiable, Equatable {
    let id: Int
    let dealershipId: Int
    let vin: String
    let make: String
    let model: String
    let year: Int
    let trim: String?
    let colour: String?
    let mileage: Int
    let listPrice: Int
    let stockedOn: String
    let status: String
    let daysInStock: Int
    let isAging: Bool
    let currentAction: VehicleAction?

    var title: String { "\(year) \(make) \(model)" }
    var statusLabel: String { Format.label(status) }
}

struct VehiclePage: Codable, Sendable {
    let items: [Vehicle]
    let total: Int
    let page: Int
    let pageSize: Int
    let agingThresholdDays: Int
}

struct Summary: Codable, Sendable, Equatable {
    let dealershipId: Int
    let asOf: String
    let agingThresholdDays: Int
    let totalVehicles: Int
    let totalStockValue: Int
    let agingVehicles: Int
    let agingStockValue: Int
    let agingWithoutAction: Int
    let oldestDaysInStock: Int?
    /// Current action of each aging vehicle, keyed by status ("NONE" = no action yet).
    let actionsByStatus: [String: Int]

    var agingShare: Double {
        totalVehicles == 0 ? 0 : Double(agingVehicles) / Double(totalVehicles)
    }
}

struct MakeFacet: Codable, Sendable, Identifiable, Hashable {
    let make: String
    let models: [String]
    let count: Int
    var id: String { make }
}

/// Proposed action a manager can log against an aging vehicle (ActionStatus.php).
enum ActionStatus: String, Codable, Sendable, CaseIterable, Identifiable {
    case underReview = "UNDER_REVIEW"
    case priceReductionPlanned = "PRICE_REDUCTION_PLANNED"
    case promotionPlanned = "PROMOTION_PLANNED"
    case transferToBranch = "TRANSFER_TO_BRANCH"
    case sendToAuction = "SEND_TO_AUCTION"
    case wholesale = "WHOLESALE"
    case noActionRequired = "NO_ACTION_REQUIRED"

    var id: String { rawValue }
    var label: String { Format.label(rawValue) }

    var symbol: String {
        switch self {
        case .underReview: "magnifyingglass"
        case .priceReductionPlanned: "tag"
        case .promotionPlanned: "megaphone"
        case .transferToBranch: "arrow.left.arrow.right"
        case .sendToAuction: "hammer"
        case .wholesale: "shippingbox"
        case .noActionRequired: "checkmark.circle"
        }
    }
}

enum SortOrder: String, CaseIterable, Identifiable, Sendable {
    case ageDesc = "age_desc"
    case ageAsc = "age_asc"
    case priceDesc = "price_desc"
    case priceAsc = "price_asc"

    var id: String { rawValue }
    var label: String {
        switch self {
        case .ageDesc: "Oldest first"
        case .ageAsc: "Newest first"
        case .priceDesc: "Price: high to low"
        case .priceAsc: "Price: low to high"
        }
    }
}

/// Filters for /vehicles, /aging-stock and /summary (VehicleIndexRequest.php).
struct VehicleFilter: Equatable, Sendable {
    /// Value of action_status that means "no action logged yet".
    static let noAction = "NONE"

    var make: String?
    var model: String?
    var minAgeDays: Int?
    var maxAgeDays: Int?
    var agingOnly = false
    var actionStatus: String?
    var sort: SortOrder = .ageDesc

    var isActive: Bool {
        make != nil || model != nil || minAgeDays != nil || maxAgeDays != nil || agingOnly || actionStatus != nil
    }

    var activeCount: Int {
        [make != nil, model != nil, minAgeDays != nil, maxAgeDays != nil, agingOnly, actionStatus != nil]
            .filter { $0 }.count
    }

    func queryItems(includeSort: Bool = true) -> [URLQueryItem] {
        var items: [URLQueryItem] = []
        if let make { items.append(.init(name: "make", value: make)) }
        if let model { items.append(.init(name: "model", value: model)) }
        if let minAgeDays { items.append(.init(name: "min_age_days", value: String(minAgeDays))) }
        if let maxAgeDays { items.append(.init(name: "max_age_days", value: String(maxAgeDays))) }
        if agingOnly { items.append(.init(name: "aging", value: "true")) }
        if let actionStatus { items.append(.init(name: "action_status", value: actionStatus)) }
        if includeSort { items.append(.init(name: "sort", value: sort.rawValue)) }
        return items
    }
}

enum Format {
    /// "PRICE_REDUCTION_PLANNED" -> "Price reduction planned" (same rule as the web app).
    static func label(_ value: String) -> String {
        let s = value.replacingOccurrences(of: "_", with: " ").lowercased()
        return s.prefix(1).uppercased() + s.dropFirst()
    }

    static func money(_ pounds: Int) -> String {
        pounds.formatted(.currency(code: "GBP").precision(.fractionLength(0)).locale(Locale(identifier: "en_GB")))
    }

    static func compactMoney(_ pounds: Int) -> String {
        "£" + pounds.formatted(.number.notation(.compactName).precision(.fractionLength(0...1)).locale(Locale(identifier: "en_GB")))
    }

    static func miles(_ n: Int) -> String {
        n.formatted(.number.locale(Locale(identifier: "en_GB"))) + " mi"
    }
}
