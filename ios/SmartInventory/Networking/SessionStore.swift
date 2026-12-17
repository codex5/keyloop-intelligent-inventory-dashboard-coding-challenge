import Foundation
import Observation
import Security

/// Signed-in state: the bearer token (kept in the Keychain), the user, the
/// dealership being looked at and the API address.
@MainActor
@Observable
final class SessionStore {
    static let defaultServer = "http://localhost:8088"
    private static let serverKey = "serverURL"
    private static let dealershipKey = "selectedDealership"

    var serverURL: String {
        didSet { UserDefaults.standard.set(serverURL, forKey: Self.serverKey) }
    }
    private(set) var token: String?
    private(set) var user: User?
    private(set) var expiresAt: Date?
    private(set) var dealerships: [Dealership] = []
    var selectedDealershipId: Int? {
        didSet { UserDefaults.standard.set(selectedDealershipId, forKey: Self.dealershipKey) }
    }
    /// True while a stored token is checked against /auth/me at launch.
    private(set) var isRestoring = false
    /// Shown on the sign-in screen after the server rejected the token.
    var notice: String?

    var isSignedIn: Bool { token != nil && user != nil }
    var selectedDealership: Dealership? { dealerships.first { $0.id == selectedDealershipId } }

    var api: APIClient {
        APIClient(baseURL: URL(string: serverURL) ?? URL(string: Self.defaultServer)!, token: token)
    }

    init() {
        serverURL = UserDefaults.standard.string(forKey: Self.serverKey) ?? Self.defaultServer
        let saved = UserDefaults.standard.integer(forKey: Self.dealershipKey)
        selectedDealershipId = saved == 0 ? nil : saved
        token = Keychain.read()
        if token != nil { isRestoring = true }
    }

    /// Checks a token saved by an earlier launch; drops it if the server no longer accepts it.
    func restore() async {
        guard token != nil else { isRestoring = false; return }
        defer { isRestoring = false }
        do {
            user = try await api.me()
            try await loadDealerships()
        } catch APIError.unauthorized {
            clear(notice: "Your session has ended. Please sign in again.")
        } catch {
            // Server unreachable: keep the token and let the user retry from the sign-in screen.
            user = nil
            notice = error.localizedDescription
        }
    }

    func signIn(email: String, password: String) async throws {
        let result = try await api.login(email: email.trimmingCharacters(in: .whitespaces), password: password)
        token = result.accessToken
        expiresAt = result.expiresAt
        Keychain.save(result.accessToken)
        user = result.user
        notice = nil
        do {
            try await loadDealerships()
        } catch {
            clear(notice: nil)
            throw error
        }
    }

    func signOut() async {
        try? await api.logout()   // revokes the token on the server; sign out locally either way
        clear(notice: nil)
    }

    /// Called when any request comes back 401 (token expired or revoked).
    func sessionExpired() {
        clear(notice: "Your session has ended. Please sign in again.")
    }

    private func loadDealerships() async throws {
        dealerships = try await api.dealerships()
        if !dealerships.contains(where: { $0.id == selectedDealershipId }) {
            selectedDealershipId = dealerships.first?.id
        }
    }

    private func clear(notice: String?) {
        Keychain.delete()
        token = nil
        user = nil
        expiresAt = nil
        dealerships = []
        self.notice = notice
    }
}

/// Stores the access token as a generic password, readable only while the device is unlocked.
enum Keychain {
    private static var query: [String: Any] { [
        kSecClass as String: kSecClassGenericPassword,
        kSecAttrService as String: "com.example.smartinventory",
        kSecAttrAccount as String: "access-token",
    ] }

    static func save(_ token: String) {
        delete()
        var item = query
        item[kSecValueData as String] = Data(token.utf8)
        item[kSecAttrAccessible as String] = kSecAttrAccessibleWhenUnlockedThisDeviceOnly
        SecItemAdd(item as CFDictionary, nil)
    }

    static func read() -> String? {
        var q = query
        q[kSecReturnData as String] = true
        q[kSecMatchLimit as String] = kSecMatchLimitOne
        var out: CFTypeRef?
        guard SecItemCopyMatching(q as CFDictionary, &out) == errSecSuccess, let data = out as? Data else { return nil }
        return String(data: data, encoding: .utf8)
    }

    static func delete() {
        SecItemDelete(query as CFDictionary)
    }
}
