using System.Net.Http;
using System.Threading;
using System.Threading.Tasks;
using ZafiroAgent.Models;

namespace ZafiroAgent.Services
{
    public interface IApiService
    {
        Task<SessionInfo> GetSessionInfoAsync(string sessionId, CancellationToken cancellationToken);
        Task<Product[]> GetProductsAsync(CancellationToken cancellationToken);
        Task<Tariff[]> GetTariffsAsync(CancellationToken cancellationToken);
        Task<PurchaseResult> PurchaseTariffAsync(string tariffId, CancellationToken cancellationToken);
        Task<PurchaseResult> PurchaseTariffAsync(string tariffId, string? balance, CancellationToken cancellationToken);
        Task<PurchaseResult> PurchaseTariffAsync(string tariffId, string? balance, decimal? bonusAmount, CancellationToken cancellationToken);
        Task<bool> EndSessionAsync(string sessionId, CancellationToken cancellationToken);
        Task<EndSessionResult?> EndSessionWithResultAsync(string sessionId, CancellationToken cancellationToken);
        Task<GuestApiResult> CallGuestApiAsync(HttpMethod method, string path, object? body, bool fromThisComputer, CancellationToken cancellationToken);
    }
}
