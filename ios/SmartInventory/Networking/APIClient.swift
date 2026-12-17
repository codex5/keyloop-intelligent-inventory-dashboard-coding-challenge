import Foundation

/// An error from the API (RFC 9457 problem+json) or from the network.
enum APIError: LocalizedError, Equatable {
    case unauthorized(String)
    case problem(status: Int, title: String, detail: String?)
    case network(String)
    case decoding(String)

    var errorDescription: String? {
        switch self {
        case .unauthorized(let detail): detail
        case .problem(_, let title, let detail): detail ?? title
        case .network(let message): message
        case .decoding(let message): "Unexpected response from the server. \(message)"
        }
    }
}

private struct Problem: Decodable {
    let title: String?
    let status: Int?
    let detail: String?
    let errors: [String: [String]]?
}

/// Thin async client for the Smart Inventory REST API (/api/v1).
struct APIClient: Sendable {
    let baseURL: URL
    var token: String?
    var session: URLSession = .shared

    static let decoder: JSONDecoder = {
        let d = JSONDecoder()
        d.keyDecodingStrategy = .convertFromSnakeCase
        d.dateDecodingStrategy = .custom { decoder in
            let c = try decoder.singleValueContainer()
            let raw = try c.decode(String.self)
            guard let date = parseISODate(raw) else {
                throw DecodingError.dataCorruptedError(in: c, debugDescription: "Bad date: \(raw)")
            }
            return date
        }
        return d
    }()

    /// The API writes microseconds ("2026-12-18T07:37:04.134893Z"), which
    /// ISO8601DateFormatter does not read, so the fraction is parsed separately.
    static func parseISODate(_ raw: String) -> Date? {
        var text = raw
        var fraction = 0.0
        if let dot = text.firstIndex(of: "."), let end = text[dot...].firstIndex(where: { $0 == "Z" || $0 == "+" || $0 == "-" }) {
            fraction = Double("0" + text[dot..<end]) ?? 0
            text.removeSubrange(dot..<end)
        }
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime]
        return f.date(from: text).map { $0.addingTimeInterval(fraction) }
    }

    // MARK: Endpoints

    func login(email: String, password: String) async throws -> LoginResponse {
        try await send("auth/login", method: "POST", body: ["email": email, "password": password])
    }

    func logout() async throws {
        let _: Empty = try await send("auth/logout", method: "POST")
    }

    func me() async throws -> User { try await send("auth/me") }

    func dealerships() async throws -> [Dealership] { try await send("dealerships") }

    func summary(dealership: Int, filter: VehicleFilter) async throws -> Summary {
        try await send("dealerships/\(dealership)/summary", query: filter.queryItems(includeSort: false))
    }

    func facets(dealership: Int) async throws -> [MakeFacet] {
        try await send("dealerships/\(dealership)/facets")
    }

    func vehicles(dealership: Int, filter: VehicleFilter, agingOnly: Bool = false, page: Int, pageSize: Int = 25) async throws -> VehiclePage {
        let path = agingOnly ? "aging-stock" : "vehicles"
        var query = filter.queryItems()
        query.append(.init(name: "page", value: String(page)))
        query.append(.init(name: "page_size", value: String(pageSize)))
        return try await send("dealerships/\(dealership)/\(path)", query: query)
    }

    func vehicle(dealership: Int, id: Int) async throws -> Vehicle {
        try await send("dealerships/\(dealership)/vehicles/\(id)")
    }

    func actions(dealership: Int, vehicle: Int) async throws -> [VehicleAction] {
        try await send("dealerships/\(dealership)/vehicles/\(vehicle)/actions")
    }

    /// The idempotency key makes a retry after a lost response safe: the server
    /// returns the first action instead of logging a second one.
    func logAction(dealership: Int, vehicle: Int, status: ActionStatus, note: String?, idempotencyKey: String) async throws -> VehicleAction {
        var body: [String: String] = ["status": status.rawValue]
        if let note, !note.isEmpty { body["note"] = note }
        return try await send(
            "dealerships/\(dealership)/vehicles/\(vehicle)/actions",
            method: "POST", body: body, headers: ["Idempotency-Key": idempotencyKey]
        )
    }

    // MARK: Transport

    private struct Empty: Decodable {}

    private func send<T: Decodable>(
        _ path: String, method: String = "GET", query: [URLQueryItem] = [],
        body: [String: String]? = nil, headers: [String: String] = [:]
    ) async throws -> T {
        var components = URLComponents(url: baseURL.appending(path: "api/v1/" + path), resolvingAgainstBaseURL: false)!
        if !query.isEmpty { components.queryItems = query }
        var request = URLRequest(url: components.url!, timeoutInterval: 20)
        request.httpMethod = method
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        if let token { request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization") }
        for (k, v) in headers { request.setValue(v, forHTTPHeaderField: k) }
        if let body {
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = try JSONSerialization.data(withJSONObject: body)
        }

        let data: Data
        let response: URLResponse
        do {
            (data, response) = try await session.data(for: request)
        } catch is CancellationError {
            throw CancellationError()
        } catch let error as URLError where error.code == .cancelled {
            throw CancellationError()
        } catch {
            throw APIError.network("Cannot reach the API at \(baseURL.absoluteString). \(error.localizedDescription)")
        }

        let status = (response as? HTTPURLResponse)?.statusCode ?? 0
        guard (200..<300).contains(status) else { throw Self.error(status: status, data: data) }
        if T.self == Empty.self { return Empty() as! T }
        do {
            return try Self.decoder.decode(T.self, from: data)
        } catch {
            throw APIError.decoding(String(describing: error))
        }
    }

    static func error(status: Int, data: Data) -> APIError {
        let p = try? JSONDecoder().decode(Problem.self, from: data)
        let title = p?.title ?? HTTPURLResponse.localizedString(forStatusCode: status).capitalized
        var detail = p?.detail
        if let first = p?.errors?.values.first?.first { detail = first }
        if status == 401 { return .unauthorized(detail ?? "Your session has ended. Please sign in again.") }
        if status == 429 { return .problem(status: status, title: title, detail: detail ?? "Too many requests. Wait a moment and try again.") }
        return .problem(status: status, title: title, detail: detail)
    }
}
